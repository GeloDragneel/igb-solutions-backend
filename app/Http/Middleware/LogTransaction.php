<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * t_transaction_logs: every insert / update / void / delete of a transaction.
 * Runs around the request: reads the record before, lets the controller do its work, reads it again after
 * and writes one log row (only when the request succeeded). A failing log never stops the transaction.
 *
 * Add it to the auth:sanctum route group (alias "txlog"). Only the paths below are logged; everything else passes through.
 */
class LogTransaction
{
    /** path prefix → module, tables and key column */
    private const MODULES = [
        'sales'                        => ['module' => 'sales',                'm' => 't_sales_invoice_master',    'd' => 't_sales_invoice_detail',    'key' => 'invoice_no'],
        'purchases'                    => ['module' => 'purchases',            'm' => 't_purchase_expense_master', 'd' => 't_purchase_expense_detail', 'key' => 'invoice_no'],
        'expenses'                     => ['module' => 'expenses',             'm' => 't_purchase_expense_master', 'd' => 't_purchase_expense_detail', 'key' => 'invoice_no'],
        'purchase-orders'              => ['module' => 'purchase_order',       'm' => 't_porder_master',           'd' => 't_porder_detail',           'key' => 'po_number'],
        'inventory/receive'            => ['module' => 'receive_inventory',    'm' => 't_grn_master',              'd' => 't_grn_detail',              'key' => 'grn_no'],
        'inventory/stocks/adjustments' => ['module' => 'inventory_adjustment', 'm' => 't_inventory_adjustment',    'd' => null,                        'key' => 'id'],
        'inventory/adjustment'         => ['module' => 'inventory_adjustment', 'm' => 't_sales_invoice_master',    'd' => 't_sales_invoice_detail',    'key' => 'invoice_no'],
        'banking/memos'                => ['module' => 'memo',                 'm' => 't_memo_master',             'd' => 't_memo_detail',             'key' => 'memo_no'],
    ];
    private const RECEIVE_MONEY = ['module' => 'receive_money', 'm' => 't_rvoucher_master', 'd' => 't_rvoucher_detail', 'key' => 'rvoucher_no'];
    private const PAY_BILL      = ['module' => 'pay_bill',      'm' => 't_pvoucher_master', 'd' => 't_pvoucher_detail', 'key' => 'pvoucher_no'];

    /** last part of the path → action (anything else under a module, e.g. /attachment, /audit, /ticket, /read, is not logged) */
    private const ACTIONS = ['void' => 'void', 'status' => 'status', 'post' => 'post', 'cancel' => 'cancel'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) return $next($request);

        $plan = null;
        try {
            $plan = $this->plan($request);
            if ($plan) $plan['old'] = $plan['find'] ? $this->snapshot($plan['cfg'], $plan['find']) : null;
        } catch (\Throwable $e) {
            Log::warning('txlog before: ' . $e->getMessage());
            $plan = null;
        }

        $response = $next($request);

        if ($plan && $response->getStatusCode() < 300) {
            try {
                $this->write($request, $response, $plan);
            } catch (\Throwable $e) {
                Log::warning('txlog write: ' . $e->getMessage());
            }
        }
        return $response;
    }

    /** which module / action / record this request is, or null when it is not logged */
    private function plan(Request $request): ?array
    {
        $path = trim(preg_replace('#^api/#', '', $request->path()), '/');
        $method = $request->method();

        // Receive Money (collections) · Pay Bill (payments, also PO advances)
        if ($method === 'POST' && preg_match('#^sales/invoice/([^/]+)/collections$#', $path, $m)) {
            return ['cfg' => self::RECEIVE_MONEY, 'action' => 'insert', 'find' => null, 'related' => urldecode($m[1])];
        }
        if ($method === 'DELETE' && preg_match('#^sales/collections/([^/]+)$#', $path, $m)) {
            return ['cfg' => self::RECEIVE_MONEY, 'action' => 'delete', 'find' => ['rvoucher_no', urldecode($m[1])]];
        }
        if ($method === 'POST' && preg_match('#^(purchases|expenses|po)/invoice/([^/]+)/payments$#', $path, $m)) {
            return ['cfg' => self::PAY_BILL, 'action' => 'insert', 'find' => null, 'related' => urldecode($m[2])];
        }
        if ($method === 'DELETE' && preg_match('#^(purchases|expenses|po)/payments/([^/]+)$#', $path, $m)) {
            return ['cfg' => self::PAY_BILL, 'action' => 'delete', 'find' => ['pvoucher_no', urldecode($m[2])]];
        }
        // longest prefix first ("inventory/stocks/adjustments" before "inventory/...")
        $prefixes = array_keys(self::MODULES);
        usort($prefixes, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($prefixes as $p) {
            if ($path !== $p && !str_starts_with($path, $p . '/')) continue;
            $rest = $path === $p ? [] : explode('/', substr($path, strlen($p) + 1));
            $cfg = self::MODULES[$p];

            // POST /module → insert · PUT /module/{id} → update · DELETE /module/{id} → delete · POST /module/{id}/void|status|post|cancel
            if (!$rest) {
                if ($method !== 'POST') return null;
                return ['cfg' => $cfg, 'action' => 'insert', 'find' => null];
            }
            $ref = $rest[0];
            if ($cfg['module'] !== 'memo' && !ctype_digit($ref)) return null;   // e.g. /sales/document-check, /purchases/override
            $find = ctype_digit($ref) && $cfg['module'] !== 'memo' ? ['id', (int) $ref] : [$cfg['key'], $ref];

            if (count($rest) === 1) {
                if ($method === 'PUT' || $method === 'PATCH') return ['cfg' => $cfg, 'action' => 'update', 'find' => $find];
                if ($method === 'DELETE') return ['cfg' => $cfg, 'action' => 'delete', 'find' => $find];
                return null;
            }
            $action = self::ACTIONS[$rest[1]] ?? null;
            if (!$action || $method !== 'POST' || count($rest) > 2) return null;
            if ($action === 'status') {                                     // /sales/{id}/status { status: VOID | CANCELLED }
                $st = strtoupper((string) $request->input('status'));
                $action = str_starts_with($st, 'VOID') ? 'void' : (str_starts_with($st, 'CANCEL') ? 'cancel' : 'status');
            }
            return ['cfg' => $cfg, 'action' => $action, 'find' => $find];
        }
        return null;
    }

    /** { master: {...}, lines: [...] } of one record, or null */
    private function snapshot(array $cfg, array $find): ?array
    {
        if (!Schema::hasTable($cfg['m'])) return null;
        $m = DB::table($cfg['m'])->where($find[0], $find[1])->first();
        if (!$m) return null;
        $lines = [];
        if ($cfg['d'] && Schema::hasTable($cfg['d']) && isset($m->{$cfg['key']})) {
            $lines = DB::table($cfg['d'])->where($cfg['key'], $m->{$cfg['key']})->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return ['master' => (array) $m, 'lines' => $lines];
    }

    private function write(Request $request, Response $response, array $plan): void
    {
        $cfg = $plan['cfg'];
        $old = $plan['old'] ?? null;

        // after: the same record · a new one is found from what the controller sent back (id / invoice_no / po_number / grn_no / memo_no)
        $find = $plan['find'];
        if (!$find) {
            $body = json_decode((string) $response->getContent(), true) ?: [];
            foreach ([$cfg['key'], 'invoice_no', 'po_number', 'grn_no', 'memo_no', 'rvoucher_no', 'pvoucher_no'] as $k) {
                if (!empty($body[$k]) && $k !== 'id') { $find = [$cfg['key'], $body[$k]]; break; }
            }
            if (!$find && !empty($body['id'])) $find = ['id', (int) $body['id']];
            if ($find && $find[0] !== 'id' && $find[0] !== $cfg['key']) $find = null;
        }
        $new = ($plan['action'] === 'delete' || !$find) ? null : $this->snapshot($cfg, $find);
        if (!$old && !$new) return;

        $rec = $new['master'] ?? $old['master'];
        $user = $request->user();
        [$type, $empId] = $this->userType($user);

        DB::table('t_transaction_logs')->insert([
            'module'       => $cfg['module'],
            'action'       => $plan['action'],
            'reference_no' => isset($rec[$cfg['key']]) ? (string) $rec[$cfg['key']] : null,
            'document_no'  => isset($rec['document_no']) && $rec['document_no'] !== '' ? mb_substr((string) $rec['document_no'], 0, 100) : null,
            'related_no'   => $plan['related'] ?? $this->relatedOf($cfg, $old ?? $new),
            'record_id'    => $rec['id'] ?? null,
            'added_by'     => $rec['added_by'] ?? $rec['entry_by'] ?? $this->clientOf($user, $old, $new),
            'user_type'    => $type,
            'user_id'      => $user?->id,
            'employee_id'  => $empId,
            'user_name'    => $this->userName($user),
            'old_data'     => $old ? json_encode($old, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            'new_data'     => $new ? json_encode($new, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            'changes'      => ($old && $new) ? json_encode($this->diff($old, $new), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            'method'       => $request->method(),
            'route'        => mb_substr($request->path(), 0, 191),
            'ip_address'   => $request->ip(),
            'user_agent'   => mb_substr((string) $request->userAgent(), 0, 255),
            'created_at'   => now(),
        ]);
    }

    /** payments: the invoice / bill / PO they were for (from their lines) */
    private function relatedOf(array $cfg, ?array $snap): ?string
    {
        if (!$snap || !in_array($cfg['module'], ['receive_money', 'pay_bill'], true)) return null;
        $l = $snap['lines'][0] ?? [];
        $no = $l['invoice_no'] ?? $l['ap_invoice_no'] ?? $snap['master']['invoice_no'] ?? null;
        return $no !== null ? mb_substr((string) $no, 0, 60) : null;
    }

    /** master fields that changed + how the lines changed */
    private function diff(array $old, array $new): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($old['master']), array_keys($new['master']))) as $k) {
            if (in_array($k, ['updated_at', 'created_at'], true)) continue;
            $a = $old['master'][$k] ?? null;
            $b = $new['master'][$k] ?? null;
            if ((string) $a !== (string) $b) $out[$k] = [$a, $b];
        }
        $strip = fn ($l) => array_diff_key($l, array_flip(['id', 'created_at', 'updated_at']));
        $o = array_map($strip, $old['lines'] ?? []);
        $n = array_map($strip, $new['lines'] ?? []);
        if (json_encode($o) !== json_encode($n)) $out['_lines'] = ['before' => count($o), 'after' => count($n)];
        return $out;
    }

    /** client account when the record itself has none: the client login / client staff's client, else the invoice it was for */
    private function clientOf($user, ?array $old, ?array $new): ?int
    {
        foreach ([$new, $old] as $snap) {
            $l = $snap['lines'][0] ?? null;
            if ($l && isset($l['added_by'])) return (int) $l['added_by'];
        }
        $class = $user ? class_basename($user) : '';
        if ($class === 'UserClient') return (int) $user->id;
        if ($class === 'UserClientStaff') return (int) ($user->user_client_id ?? 0) ?: null;
        return null;
    }

    /** client (the client's own login) · employee (everyone else: staff of the client or of the office) */
    private function userType($user): array
    {
        if (!$user) return [null, null];
        $class = class_basename($user);
        // two kinds only: the client's own login, or an employee (staff) acting for the client
        $type = $class === 'UserClient' ? 'client' : 'employee';
        return [$type, $user->employee_id ?? null];
    }

    private function userName($user): ?string
    {
        if (!$user) return null;
        $full = trim(implode(' ', array_filter([$user->first_name ?? null, $user->last_name ?? null])));
        $name = $user->name ?? ($full !== '' ? $full : null) ?? $user->username ?? $user->email ?? null;
        return $name !== null ? mb_substr((string) $name, 0, 150) : null;
    }
}