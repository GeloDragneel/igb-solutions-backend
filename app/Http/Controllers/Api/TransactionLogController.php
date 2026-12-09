<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin → Logs: t_transaction_logs (written by the LogTransaction middleware)
 *   GET /api/transaction-logs?from=2026-12-01&to=2026-12-31&q=&module=&action=&user_type=
 *   GET /api/transaction-logs/{id}
 * Only the logs of the client account in use.
 */
class TransactionLogController extends SalesController
{
    const T = 't_transaction_logs';

    public function logIndex(Request $request)
    {
        $d = $request->validate([
            'from'      => ['required', 'date'],
            'to'        => ['required', 'date'],
            'q'         => ['nullable', 'string', 'max:100'],
            'module'    => ['nullable', 'string', 'max:40'],
            'action'    => ['nullable', 'string', 'max:20'],
            'user_type' => ['nullable', 'string', 'max:20'],
        ]);
        $by = (int) $this->addedByFor($request);
        if (!$by || !Schema::hasTable(self::T)) return response()->json(['rows' => [], 'limited' => false]);

        $q = DB::table(self::T)->where('added_by', $by)
            ->whereBetween('created_at', [$d['from'] . ' 00:00:00', $d['to'] . ' 23:59:59'])
            ->when($d['module'] ?? null, fn ($w, $v) => $w->where('module', $v))
            ->when($d['action'] ?? null, fn ($w, $v) => $w->where('action', $v))
            ->when($d['user_type'] ?? null, fn ($w, $v) => $w->where('user_type', $v))
            // search: the generated no (invoice_no / PO / GRN / RV / PV …), the document no, the invoice a payment is for, or who
            ->when(trim((string) ($d['q'] ?? '')), function ($w, $v) {
                $like = '%' . addcslashes($v, '%_\\') . '%';
                $w->where(fn ($x) => $x->where('reference_no', 'like', $like)->orWhere('document_no', 'like', $like)
                    ->orWhere('related_no', 'like', $like)->orWhere('user_name', 'like', $like));
            });

        $limit = 2000;
        $rows = $q->orderByDesc('id')->limit($limit + 1)
            ->get(['id', 'module', 'action', 'reference_no', 'document_no', 'related_no', 'user_type', 'user_id', 'employee_id', 'user_name', 'changes', 'created_at']);

        return response()->json([
            'limited' => $rows->count() > $limit,
            'rows' => $rows->take($limit)->map(fn ($r) => [
                'id' => $r->id, 'module' => $r->module, 'action' => $r->action,
                'reference_no' => $r->reference_no, 'document_no' => $r->document_no, 'related_no' => $r->related_no,
                'user_type' => $r->user_type, 'user_name' => $r->user_name ?: ('#' . $r->user_id),
                'changed' => $r->changes ? count(json_decode($r->changes, true) ?: []) : null,
                'created_at' => (string) $r->created_at,
            ])->values(),
        ]);
    }

    public function logShow(Request $request, int $id)
    {
        $by = (int) $this->addedByFor($request);
        $r = DB::table(self::T)->where('id', $id)->where('added_by', $by)->first();
        if (!$r) return response()->json(['message' => 'Log not found.'], 404);
        $row = (array) $r;
        foreach (['old_data', 'new_data', 'changes'] as $k) $row[$k] = $r->$k ? json_decode($r->$k, true) : null;
        // the same record laid out like the Ticket popup (names instead of ids)
        $row['old_view'] = $row['old_data'] ? $this->view($by, $row['old_data']) : null;
        $row['new_view'] = $row['new_data'] ? $this->view($by, $row['new_data']) : null;
        return response()->json($row);
    }

    /* ---------- one snapshot { master, lines } → the fields shown in the popup ---------- */
    private array $cache = [];

    private function name(string $table, $id, string $col = 'name'): ?string
    {
        if ($id === null || $id === '' || !Schema::hasTable($table)) return null;
        $k = "$table|$col|$id";
        if (!array_key_exists($k, $this->cache)) {
            try { $this->cache[$k] = DB::table($table)->where('id', $id)->value($col); }
            catch (\Throwable $e) { $this->cache[$k] = null; }        // column not in this table
        }
        return $this->cache[$k];
    }

    private function account(int $by, $code): ?string
    {
        if (!$code) return null;
        $k = "acct|$code";
        $n = $this->cache[$k] ??= DB::table('m_charts_of_account')->where('added_by', $by)->where('account_code', $code)->value('account_name');
        return $n ? "{$code} - {$n}" : (string) $code;
    }

    private function first(array $row, array $keys)
    {
        foreach ($keys as $k) if (array_key_exists($k, $row) && $row[$k] !== null && $row[$k] !== '') return $row[$k];
        return null;
    }

    private function view(int $by, array $snap): array
    {
        $m = $snap['master'] ?? [];
        $partyId = $this->first($m, ['customer_id', 'vendor_id', 'party_id', 'supplier_id']);
        $party = $partyId && Schema::hasTable('m_vendor_customer') ? DB::table('m_vendor_customer')->where('id', $partyId)->first() : null;
        $statusId = $this->first($m, ['invoice_status_id', 'po_status_id']);
        $status = $statusId !== null ? ($this->name('m_invoice_status', $statusId) ?? (string) $statusId) : ($m['status'] ?? null);

        $lines = array_map(function ($l) use ($by) {
            $itemId = $l['item_id'] ?? null;
            $item = $itemId ? ($this->name('m_items', $itemId, 'description')) : null;
            $code = $itemId ? $this->name('m_items', $itemId, 'item_code') : null;
            $qty = (float) ($this->first($l, ['quantity', 'qty']) ?? 0);
            $total = (float) ($this->first($l, ['amount', 'total', 'sub_total']) ?? 0);
            return [
                'description' => trim(implode(' - ', array_filter([$code, $item ?? $this->first($l, ['description', 'item_description', 'particulars'])]))) ?: null,
                'account'     => $this->account($by, $l['account_code'] ?? null),
                'unit_type'   => $this->name('m_unit_type', $l['unit_type_id'] ?? null),
                'quantity'    => $qty,
                'price'       => (float) ($this->first($l, ['unit_price', 'price', 'unit_cost', 'cost']) ?? ($qty ? $total / $qty : 0)),
                'total'       => $total,
                'vat'         => (float) ($this->first($l, ['input_vat', 'output_vat', 'vat']) ?? 0),
                'net_of_vat'  => (float) ($l['net_of_vat'] ?? 0),
                'vat_exempt'  => (float) ($l['vat_exempt'] ?? 0),
                'non_vat'     => (float) ($l['non_vat'] ?? 0),
                'zero_rated'  => (float) ($l['zero_rated'] ?? 0),
                'ref'         => $this->first($l, ['invoice_no', 'ap_invoice_no', 'po_number']),
            ];
        }, $snap['lines'] ?? []);

        return [
            'party'          => $party->name ?? null,
            'party_tin'      => $party->tin ?? null,
            'party_branch'   => $party->branch_code ?? null,
            'date'           => substr((string) $this->first($m, ['transaction_date', 'po_date', 'grn_date', 'memo_date', 'rv_date', 'pv_date', 'date']), 0, 10) ?: null,
            'currency'       => $m['currency'] ?? null,
            'ex_rate'        => $m['ex_rate'] ?? null,
            'invoice_status' => $status,
            'remarks'        => $this->first($m, ['remarks', 'reason', 'particulars', 'memo']),
            'declared_month' => $m['declared_month'] ?? null,
            'invoice_no'     => $this->first($m, ['invoice_no', 'po_number', 'grn_no', 'memo_no', 'rvoucher_no', 'pvoucher_no']),
            'document_no'    => $m['document_no'] ?? null,
            'document_type'  => $this->name('m_document_type', $m['document_type_id'] ?? null),
            'account'        => $this->account($by, $m['account_code'] ?? null),
            'attachment'     => $m['attachment'] ?? null,
            'bank'           => $this->first($m, ['bank', 'payment_type']),
            'lines'          => $lines,
            'sub_total'      => (float) ($m['sub_total'] ?? 0),
            'atc_vt'         => $this->name('m_atc', $m['atc_vt_id'] ?? null, 'atc_code') ?? ($m['atc_vt_id'] ?? null),
            'vt_2307'        => (float) ($m['2307_vt'] ?? 0),
            'vt_month'       => $m['2307_vt_declared_month'] ?? null,
            'atc_it'         => $this->name('m_atc', $m['atc_it_id'] ?? null, 'atc_code') ?? ($m['atc_it_id'] ?? null),
            'it_2307'        => (float) ($m['2307_it'] ?? 0),
            'it_month'       => $m['2307_it_declared_month'] ?? null,
            'discount'       => (float) ($m['discount_amount'] ?? 0),
            'total'          => (float) ($this->first($m, ['grand_total', 'total', 'amount']) ?? 0),
        ];
    }
}