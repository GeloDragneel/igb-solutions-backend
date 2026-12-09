<?php

namespace App\Http\Controllers\Api;

use App\Models\ChartsOfAccount;
use App\Models\DeclaredMonthSettings;
use App\Services\InventoryCosting;
use App\Support\PaymentAccounts as PA;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banking → Credit Memo / Debit Memo   (t_memo_master / t_memo_detail)
 *
 *   CM · customer   return / discount on a sales invoice
 *        Dr Sales (line account) · Dr Output VAT · Cr AR (the invoice's account)
 *        returned Stock Items: + qty on hand · Dr Inventory · Cr Cost of Sales (at the item's cost)
 *   DM · customer   extra charge (delivery, interest, under-billing …)
 *        Dr AR · Cr income (line account) · Cr Output VAT
 *   DM · supplier   return / deduction on a vendor bill
 *        Dr AP (the bill's account) · Cr line account (Inventory / Purchases / Expense) · Cr Input VAT
 *        returned Stock Items: − qty on hand
 *
 * VAT is in the memo's declared month. The invoice / bill it refers to gets its balance and PAID / PARTIAL / UNPAID again.
 * No edit: VOID and make a new one (like an issued BIR document).
 */
class MemoController extends SalesController
{
    const MM = 't_memo_master';
    const MD = 't_memo_detail';
    const SM = 't_sales_invoice_master';
    const SD = 't_sales_invoice_detail';
    const PM = 't_purchase_expense_master';
    const PD = 't_purchase_expense_detail';

    private static array $colCache = [];

    private function cols(string $t): array
    {
        return self::$colCache[$t] ??= Schema::hasTable($t) ? Schema::getColumnListing($t) : [];
    }

    private function only(string $t, array $row): array
    {
        return array_intersect_key($row, array_flip($this->cols($t)));
    }

    private function names(int $by)
    {
        return ChartsOfAccount::where('added_by', $by)->pluck('account_name', 'account_code');
    }

    private function locked(?int $caid, string $month): bool
    {
        return $caid && DeclaredMonthSettings::where('ca_id', $caid)->where('declared_month', $month)->exists();
    }

    private function partyCol(): string
    {
        return in_array('vendor_id', $this->cols(self::PM), true) ? 'vendor_id' : 'customer_id';
    }

    /** CM / DM customer → the sales invoice · DM supplier → the vendor bill */
    private function refInvoice(int $by, string $side, ?string $no): ?object
    {
        if (!$no) return null;
        if ($side === 'customer') return DB::table(self::SM)->where('added_by', $by)->where('invoice_no', $no)->first();
        return DB::table(self::PM)->where('added_by', $by)->where('invoice_no', $no)->first();
    }

    /** the first posting account whose name matches (AR / AP when there is no invoice) */
    private function accountLike(int $by, string $rx): ?string
    {
        return ChartsOfAccount::where('added_by', $by)->where('root_name', '!=', '0')->orderBy('account_code')
            ->get(['account_code', 'account_name'])->first(fn ($a) => preg_match($rx, (string) $a->account_name))?->account_code;
    }

    /* =====================================================================
       LIST · GET /api/banking/memos?type=CM|DM&from=2026-01&to=2026-12
       ===================================================================== */
    public function memoIndex(Request $request)
    {
        $d = $request->validate(['type' => ['required', 'in:CM,DM'], 'from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m']]);
        $by = (int) $this->addedByFor($request);
        if (!$by || !Schema::hasTable(self::MM)) return response()->json([]);

        $rows = DB::table(self::MM . ' as M')->leftJoin('m_vendor_customer as P', 'P.id', '=', 'M.party_id')
            ->where('M.added_by', $by)->where('M.memo_type', $d['type'])
            ->whereBetween('M.declared_month', [$d['from'], $d['to']])
            ->orderByDesc('M.memo_date')->orderByDesc('M.id')
            ->get(['M.*', DB::raw("COALESCE(P.name, '—') AS party")]);

        return response()->json($rows->map(fn ($r) => [
            'id' => $r->id, 'memo_no' => $r->memo_no, 'memo_type' => $r->memo_type, 'side' => $r->side,
            'date' => substr((string) $r->memo_date, 0, 10), 'declared_month' => $r->declared_month,
            'party' => $r->party, 'ref_invoice_no' => $r->ref_invoice_no, 'ref_document_no' => $r->ref_document_no, 'ref_type' => $r->ref_type,
            'document_no' => $r->document_no, 'reason' => $r->reason, 'remarks' => $r->remarks,
            'net_amount' => round((float) $r->net_amount, 2), 'vat_amount' => round((float) $r->vat_amount, 2), 'total' => round((float) $r->total, 2),
            'return_stock' => (bool) $r->return_stock, 'status' => $r->status,
        ]));
    }

    /* =====================================================================
       LOOKUPS · GET /api/banking/memos/lookups?side=customer|supplier
       ===================================================================== */
    public function memoLookups(Request $request)
    {
        $d = $request->validate(['side' => ['required', 'in:customer,supplier']]);
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json(['parties' => [], 'accounts' => [], 'items' => []]);

        $parties = DB::table('m_vendor_customer')->where('entry_by', $by)
            ->where('user_type', $d['side'] === 'customer' ? 'Customer' : 'Vendor')->orderBy('name')->get(['id', 'name', 'tin']);
        $accounts = ChartsOfAccount::where('added_by', $by)->where('root_name', '!=', '0')->orderBy('account_code')->get(['account_code', 'account_name']);
        $items = DB::table('m_items')->where('added_by', $by)->orderBy('description')
            ->get(array_values(array_intersect(['id', 'item_code', 'description', 'item_class_id', 'price', 'last_unit_cost',
                'gl_sales_account', 'gl_inventory_account', 'gl_cost_of_sales_account', 'input_vat_account', 'output_vat_account', 'unit_type_id'], $this->cols('m_items'))));

        return response()->json([
            'parties' => $parties, 'accounts' => $accounts, 'items' => $items,
            'default_ar' => $this->accountLike($by, '/receivable/i'), 'default_ap' => $this->accountLike($by, '/payable\s*-?\s*trade|accounts\s*payable/i'),
            'stock_classes' => InventoryCosting::STOCK_ITEM_CLASSES,
        ]);
    }

    /* =====================================================================
       INVOICES OF A PARTY · GET /api/banking/memos/invoices?side=&party_id=
       sales invoices (customer) · purchase / expense bills (supplier), not void, with what is already on memos
       ===================================================================== */
    public function memoInvoices(Request $request)
    {
        $d = $request->validate(['side' => ['required', 'in:customer,supplier'], 'party_id' => ['required', 'integer']]);
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json([]);

        if ($d['side'] === 'customer') {
            $rows = DB::table(self::SM . ' as I')->leftJoin('m_invoice_status as S', 'S.id', '=', 'I.invoice_status_id')
                ->where('I.added_by', $by)->where('I.customer_id', $d['party_id'])->where('I.invoice_status_id', '<>', 5)
                ->where(fn ($w) => $w->whereNull('I.trans_type')->orWhereNotIn('I.trans_type', ['invalid', 'adjustment']))
                ->orderByDesc('I.transaction_date')->limit(300)
                ->get(['I.invoice_no', 'I.document_no', 'I.transaction_date', 'I.grand_total', 'I.account_code', DB::raw('S.name AS status')]);
            $type = 'sales';
        } else {
            $rows = DB::table(self::PM . ' as I')->leftJoin('m_invoice_status as S', 'S.id', '=', 'I.invoice_status_id')
                ->where('I.added_by', $by)->where('I.' . $this->partyCol(), $d['party_id'])->where('I.invoice_status_id', '<>', 5)
                ->orderByDesc('I.transaction_date')->limit(300)
                ->get(['I.invoice_no', 'I.document_no', 'I.transaction_date', 'I.grand_total', 'I.account_code', 'I.trans_type', DB::raw('S.name AS status')]);
            $type = null;
        }
        $memo = $this->memoTotals($rows->pluck('invoice_no')->all());
        return response()->json($rows->map(fn ($r) => [
            'invoice_no' => $r->invoice_no, 'document_no' => $r->document_no, 'date' => substr((string) $r->transaction_date, 0, 10),
            'total' => round((float) $r->grand_total, 2), 'account_code' => $r->account_code, 'status' => $r->status,
            'type' => $type ?? (strtolower((string) ($r->trans_type ?? '')) === 'expenses' ? 'expenses' : 'purchases'),
            'credited' => round((float) ($memo[$r->invoice_no]['less'] ?? 0), 2), 'charged' => round((float) ($memo[$r->invoice_no]['more'] ?? 0), 2),
        ])->values());
    }

    /** posted memos per invoice: less = CM customer / DM supplier · more = DM customer */
    private function memoTotals(array $nos): array
    {
        if (!$nos || !Schema::hasTable(self::MM)) return [];
        $out = [];
        foreach (DB::table(self::MM)->whereIn('ref_invoice_no', $nos)->where('status', 'posted')->get(['ref_invoice_no', 'memo_type', 'side', 'total']) as $m) {
            $k = ($m->memo_type === 'DM' && $m->side === 'customer') ? 'more' : 'less';
            $out[$m->ref_invoice_no][$k] = ($out[$m->ref_invoice_no][$k] ?? 0) + (float) $m->total;
        }
        return $out;
    }

    /* =====================================================================
       LINES OF AN INVOICE · GET /api/banking/memos/invoice-lines?side=&invoice_no=
       with the qty still open for a return (invoice qty − already on posted memos)
       ===================================================================== */
    public function memoInvoiceLines(Request $request)
    {
        $d = $request->validate(['side' => ['required', 'in:customer,supplier'], 'invoice_no' => ['required', 'string', 'max:60']]);
        $by = (int) $this->addedByFor($request);
        $inv = $this->refInvoice($by, $d['side'], $d['invoice_no']);
        if (!$inv) return response()->json(['message' => 'Invoice not found.'], 404);

        $t = $d['side'] === 'customer' ? self::SD : self::PD;
        $lines = DB::table("{$t} as L")->leftJoin('m_items as I', 'I.id', '=', 'L.item_id')->where('L.invoice_no', $inv->invoice_no)->orderBy('L.id')
            ->get(['L.id', 'L.item_id', 'L.unit_type_id', 'L.quantity', 'L.unit_price', 'L.amount', 'L.discount_amount', 'L.account_code',
                'L.input_vat', 'L.net_of_vat', 'L.vat_exempt', 'L.non_vat', 'L.zero_rated', 'I.item_code', 'I.description', 'I.item_class_id']);
        $used = Schema::hasTable(self::MD) ? DB::table(self::MD . ' as D')->join(self::MM . ' as M', 'M.memo_no', '=', 'D.memo_no')
            ->where('M.ref_invoice_no', $inv->invoice_no)->where('M.status', 'posted')->whereNotNull('D.ref_line_id')
            ->groupBy('D.ref_line_id')->selectRaw('D.ref_line_id, SUM(D.quantity) AS q, SUM(D.amount) AS a')->get()->keyBy('ref_line_id') : collect();

        return response()->json([
            'invoice' => ['invoice_no' => $inv->invoice_no, 'document_no' => $inv->document_no, 'total' => round((float) $inv->grand_total, 2),
                'account_code' => $inv->account_code, 'date' => substr((string) $inv->transaction_date, 0, 10)],
            'lines' => $lines->map(function ($l) use ($used) {
                $qty = (float) $l->quantity;
                $amt = (float) $l->amount - (float) ($l->discount_amount ?? 0);
                $vatType = (float) $l->input_vat > 0 ? 'vatable' : ((float) $l->zero_rated > 0 ? 'zero' : ((float) $l->vat_exempt > 0 ? 'exempt' : ((float) $l->non_vat > 0 ? 'nonvat' : 'vatable')));
                $u = $used[$l->id] ?? null;
                return [
                    'ref_line_id' => $l->id, 'item_id' => $l->item_id, 'item_code' => $l->item_code, 'description' => $l->description,
                    'unit_type_id' => $l->unit_type_id, 'account_code' => $l->account_code, 'vat_type' => $vatType,
                    'quantity' => $qty, 'unit_price' => $qty ? round($amt / $qty, 4) : (float) $l->unit_price, 'amount' => round($amt, 2),
                    'open_qty' => round(max(0, $qty - (float) ($u->q ?? 0)), 4), 'open_amount' => round(max(0, $amt - (float) ($u->a ?? 0)), 2),
                    'is_stock' => in_array((int) $l->item_class_id, InventoryCosting::STOCK_ITEM_CLASSES, true),
                ];
            }),
        ]);
    }

    /* =====================================================================
       SHOW · GET /api/banking/memos/{no}
       ===================================================================== */
    public function memoShow(Request $request, string $no)
    {
        $by = (int) $this->addedByFor($request);
        $m = DB::table(self::MM)->where('added_by', $by)->where('memo_no', $no)->first();
        if (!$m) return response()->json(['message' => 'Memo not found.'], 404);
        $lines = DB::table(self::MD . ' as D')->leftJoin('m_items as I', 'I.id', '=', 'D.item_id')->where('D.memo_no', $no)->orderBy('D.id')
            ->get(['D.*', 'I.item_code', DB::raw('I.description AS item_name')]);
        $party = $m->party_id ? DB::table('m_vendor_customer')->where('id', $m->party_id)->value('name') : null;
        return response()->json(['memo' => (array) $m + ['party' => $party], 'lines' => $lines]);
    }

    /* =====================================================================
       SAVE · POST /api/banking/memos
       { memo_type CM|DM, side customer|supplier, memo_date, declared_month, party_id, ref_invoice_no?, document_no?, reason?, remarks?,
         account_code? (no invoice), return_stock, lines: [{ ref_line_id?, item_id?, unit_type_id?, description?, account_code, quantity, unit_price, vat_type }] }
       ===================================================================== */
    public function memoStore(Request $request)
    {
        $d = $request->validate([
            'memo_type' => ['required', 'in:CM,DM'],
            'side' => ['required', 'in:customer,supplier'],
            'memo_date' => ['required', 'date'],
            'declared_month' => ['required', 'date_format:Y-m'],
            'party_id' => ['required', 'integer', 'min:1'],
            'ref_invoice_no' => ['nullable', 'string', 'max:60'],
            'document_no' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:60'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'account_code' => ['nullable', 'string', 'max:20'],
            'return_stock' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*.ref_line_id' => ['nullable', 'integer'],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.unit_type_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.account_code' => ['required', 'string', 'max:20'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'gt:0'],
            'lines.*.vat_type' => ['required', 'in:vatable,exempt,zero,nonvat'],
        ], [
            'party_id.min' => 'Pick the customer / supplier.', 'party_id.required' => 'Pick the customer / supplier.',
            'lines.required' => 'Add at least one line.', 'lines.*.account_code.required' => 'Every line needs an account.',
            'lines.*.quantity.gt' => 'Qty must be more than 0.', 'lines.*.unit_price.gt' => 'Amount must be more than 0.',
        ]);
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json(['message' => 'No client account selected.'], 422);
        if (!Schema::hasTable(self::MM)) return response()->json(['message' => 'Run the migration first.'], 500);

        // CM is for customers only · supplier side is DM (the buyer issues a Debit Memo to the supplier)
        if ($d['memo_type'] === 'CM' && $d['side'] !== 'customer') return response()->json(['message' => 'A Credit Memo is issued to a customer. For a supplier, use a Debit Memo.'], 422);
        if ($this->locked($this->caidFor($request), $d['declared_month'])) return response()->json(['message' => 'Declared Month is disabled'], 422);

        $lessens = !($d['memo_type'] === 'DM' && $d['side'] === 'customer');    // CM customer / DM supplier lower the invoice
        $inv = $this->refInvoice($by, $d['side'], $d['ref_invoice_no'] ?? null);
        if (!empty($d['ref_invoice_no']) && !$inv) return response()->json(['message' => 'The invoice was not found.'], 404);
        if ($lessens && !$inv) return response()->json(['message' => 'Pick the invoice / bill this memo is for.'], 422);
        if ($inv && (int) $inv->invoice_status_id === 5) return response()->json(['message' => 'That invoice is void.'], 422);
        if ($inv && (int) ($inv->{$d['side'] === 'customer' ? 'customer_id' : $this->partyCol()} ?? 0) !== (int) $d['party_id']) {
            return response()->json(['message' => 'That invoice belongs to another customer / supplier.'], 422);
        }

        // header account: the invoice's (AR / AP / cash) · no invoice → the one picked, else the first Receivable account
        $acct = $inv->account_code ?? ($d['account_code'] ?? null) ?: $this->accountLike($by, $d['side'] === 'customer' ? '/receivable/i' : '/payable/i');
        if (!$acct) return response()->json(['message' => 'Pick the Receivable / Payable account.'], 422);

        // lines: VAT inclusive amount → net / VAT (same 12/112 split as Sales and Purchases)
        $rows = [];
        $sum = ['net' => 0.0, 'vat' => 0.0, 'exempt' => 0.0, 'zero' => 0.0, 'non' => 0.0, 'total' => 0.0];
        $refLines = $inv ? DB::table($d['side'] === 'customer' ? self::SD : self::PD)->where('invoice_no', $inv->invoice_no)->get()->keyBy('id') : collect();
        $used = $inv ? DB::table(self::MD . ' as D')->join(self::MM . ' as M', 'M.memo_no', '=', 'D.memo_no')
            ->where('M.ref_invoice_no', $inv->invoice_no)->where('M.status', 'posted')->whereNotNull('D.ref_line_id')
            ->groupBy('D.ref_line_id')->selectRaw('D.ref_line_id, SUM(D.quantity) AS q')->pluck('q', 'ref_line_id') : collect();
        $stockClasses = InventoryCosting::STOCK_ITEM_CLASSES;
        $itemInfo = DB::table('m_items')->whereIn('id', collect($d['lines'])->pluck('item_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');

        foreach ($d['lines'] as $i => $l) {
            $qty = (float) $l['quantity'];
            if (!empty($l['ref_line_id'])) {
                $ref = $refLines[(int) $l['ref_line_id']] ?? null;
                if (!$ref) return response()->json(['message' => 'Line ' . ($i + 1) . ' is not on that invoice.'], 422);
                $open = (float) $ref->quantity - (float) ($used[$ref->id] ?? 0);
                if ($lessens && $qty > $open + 0.00005) return response()->json(['message' => 'Line ' . ($i + 1) . ': only ' . round($open, 4) . ' left on the invoice.'], 422);
            }
            $amount = $this->r4($qty * (float) $l['unit_price']);
            $vat = $net = $ex = $zr = $nv = 0.0;
            switch ($l['vat_type']) {
                case 'exempt': $ex = $amount; break;
                case 'zero': $zr = $amount; break;
                case 'nonvat': $nv = $amount; break;
                default: $vat = $this->r4($amount * 12 / 112); $net = $this->r4($amount - $vat);
            }
            $item = !empty($l['item_id']) ? ($itemInfo[(int) $l['item_id']] ?? null) : null;
            $isStock = $item && in_array((int) $item->item_class_id, $stockClasses, true);
            $base = $isStock ? $this->r4($qty * InventoryCosting::factor((int) $item->id, $l['unit_type_id'] ?? null)) : 0.0;
            // cost of a returned unit: customer return → the item's cost now · supplier return → what the bill paid (net) per base unit
            $unitCost = 0.0;
            if ($isStock && $base > 0) {
                $unitCost = $d['side'] === 'supplier'
                    ? $this->r4(($net + $ex + $zr + $nv) / $base)
                    : (float) ($item->last_unit_cost ?? 0);
            }
            $rows[] = [
                'ref_line_id' => $l['ref_line_id'] ?? null, 'item_id' => $l['item_id'] ?? null, 'unit_type_id' => $l['unit_type_id'] ?? null,
                'description' => $l['description'] ?? ($item->description ?? null), 'account_code' => $l['account_code'],
                'quantity' => $qty, 'unit_price' => (float) $l['unit_price'], 'vat_type' => $l['vat_type'], 'amount' => $amount,
                'net_of_vat' => $net, 'vat' => $vat, 'vat_exempt' => $ex, 'zero_rated' => $zr, 'non_vat' => $nv,
                'base_qty' => $base, 'unit_cost' => $unitCost,
            ];
            $sum['net'] += $net; $sum['vat'] += $vat; $sum['exempt'] += $ex; $sum['zero'] += $zr; $sum['non'] += $nv; $sum['total'] += $amount;
        }
        $sum = array_map(fn ($v) => $this->r4($v), $sum);

        // can't lower an invoice below 0
        if ($lessens && $inv) {
            $tot = $this->memoTotals([$inv->invoice_no])[$inv->invoice_no] ?? [];
            $left = round((float) $inv->grand_total + (float) ($tot['more'] ?? 0) - (float) ($tot['less'] ?? 0), 2);
            if ($sum['total'] > $left + 0.01) return response()->json(['message' => 'More than what is left on the invoice (' . number_format($left, 2) . ').'], 422);
        }

        $returnStock = !empty($d['return_stock']) && $lessens;
        $prefix = $d['memo_type'];
        return DB::transaction(function () use ($request, $by, $d, $inv, $acct, $rows, $sum, $returnStock, $prefix) {
            $p = $prefix . '-' . date('ymd') . '-';
            $n = DB::table(self::MM)->where('memo_no', 'like', $p . '%')->count() + 1;
            do { $no = $p . str_pad((string) $n++, 3, '0', STR_PAD_LEFT); } while (DB::table(self::MM)->where('memo_no', $no)->exists());

            DB::table(self::MM)->insert([
                'memo_no' => $no, 'memo_type' => $d['memo_type'], 'side' => $d['side'], 'memo_date' => $d['memo_date'], 'declared_month' => $d['declared_month'],
                'party_id' => $d['party_id'], 'ref_invoice_no' => $inv->invoice_no ?? null, 'ref_document_no' => $inv->document_no ?? null,
                'ref_type' => $inv ? ($d['side'] === 'customer' ? 'sales' : (strtolower((string) ($inv->trans_type ?? '')) === 'expenses' ? 'expenses' : 'purchases')) : null,
                'document_no' => $d['document_no'] ?? null, 'account_code' => $acct, 'reason' => $d['reason'] ?? null, 'remarks' => $d['remarks'] ?? null,
                'net_amount' => $sum['net'], 'vat_amount' => $sum['vat'], 'exempt_amount' => $sum['exempt'], 'zero_rated_amount' => $sum['zero'],
                'total' => $sum['total'], 'return_stock' => $returnStock ? 1 : 0, 'status' => 'posted', 'added_by' => $by,
                'employee_id' => $request->user()->employee_id ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($rows as $r) DB::table(self::MD)->insert($r + ['memo_no' => $no, 'created_at' => now(), 'updated_at' => now()]);

            if ($returnStock) $this->stockMove($no, $d['side'] === 'customer' ? +1 : -1);
            if ($inv) $this->settle($by, $d['side'], $inv->invoice_no);

            return response()->json(['memo_no' => $no, 'total' => round($sum['total'], 2), 'message' => "{$no} saved – " . number_format($sum['total'], 2)]);
        });
    }

    /* =====================================================================
       VOID · POST /api/banking/memos/{no}/void   stock and the invoice balance go back
       ===================================================================== */
    public function memoVoid(Request $request, string $no)
    {
        $by = (int) $this->addedByFor($request);
        $m = DB::table(self::MM)->where('added_by', $by)->where('memo_no', $no)->first();
        if (!$m) return response()->json(['message' => 'Memo not found.'], 404);
        if ($m->status === 'void') return response()->json(['message' => 'Already void.'], 422);
        if ($this->locked($this->caidFor($request), (string) $m->declared_month)) return response()->json(['message' => 'Declared Month is disabled'], 422);

        DB::transaction(function () use ($by, $m) {
            if ($m->return_stock) $this->stockMove($m->memo_no, $m->side === 'customer' ? -1 : +1);
            DB::table(self::MM)->where('id', $m->id)->update(['status' => 'void', 'updated_at' => now()]);
            if ($m->ref_invoice_no) $this->settle($by, $m->side, $m->ref_invoice_no);
        });
        return response()->json(['message' => "{$no} voided"]);
    }

    /* =====================================================================
       JOURNAL · GET /api/banking/memos/{no}/journal
       ===================================================================== */
    public function memoJournal(Request $request, string $no)
    {
        $by = (int) $this->addedByFor($request);
        $m = DB::table(self::MM)->where('added_by', $by)->where('memo_no', $no)->first();
        if (!$m || $m->status === 'void') return response()->json(['journal' => [], 'collection' => [], 'collection_label' => 'STOCK']);
        return response()->json(self::journalOf($m, $this->names($by)));
    }

    /** the entries of one memo (also used by the General Ledger) → { journal, collection (stock part), collection_label } */
    public static function journalOf(object $m, $names): array
    {
        $lines = DB::table(self::MD . ' as D')->leftJoin('m_items as I', 'I.id', '=', 'D.item_id')->where('D.memo_no', $m->memo_no)
            ->get(['D.*', 'I.input_vat_account', 'I.output_vat_account', 'I.gl_inventory_account', 'I.gl_cost_of_sales_account']);
        $nm = fn ($c) => (string) ($names[$c] ?? '');
        $add = function (array &$rows, ?string $code, float $dr, float $cr) use ($nm) {
            $code = (string) ($code ?: '0');
            if (round($dr, 2) == 0 && round($cr, 2) == 0) return;
            foreach ($rows as &$r) {
                if ($r['account_code'] === $code) { $r['debit'] += round($dr, 2); $r['credit'] += round($cr, 2); return; }
            }
            $rows[] = ['account_code' => $code, 'account_name' => $nm($code), 'debit' => round($dr, 2), 'credit' => round($cr, 2)];
        };

        $rows = [];
        $customer = $m->side === 'customer';
        $lessens = !($m->memo_type === 'DM' && $customer);
        foreach ($lines as $l) {
            $net = (float) $l->net_of_vat + (float) $l->vat_exempt + (float) $l->zero_rated + (float) $l->non_vat;
            $vatAcct = $customer ? ($l->output_vat_account ?: null) : ($l->input_vat_account ?: null);
            if ($customer && $lessens) {          // CM customer: Dr Sales · Dr Output VAT
                $add($rows, $l->account_code, $net, 0);
                $add($rows, $vatAcct, (float) $l->vat, 0);
            } elseif ($customer) {                // DM customer: Cr income · Cr Output VAT
                $add($rows, $l->account_code, 0, $net);
                $add($rows, $vatAcct, 0, (float) $l->vat);
            } else {                              // DM supplier: Cr line account · Cr Input VAT
                $add($rows, $l->account_code, 0, $net);
                $add($rows, $vatAcct, 0, (float) $l->vat);
            }
        }
        // the AR / AP (or cash) side
        $total = round((float) $m->total, 2);
        if ($customer && $lessens) $add($rows, $m->account_code, 0, $total);
        else $add($rows, $m->account_code, $total, 0);
        // debits first
        usort($rows, fn ($a, $b) => ($b['debit'] <=> $a['debit']));

        // returned goods (customer CM): Dr Inventory · Cr Cost of Sales at cost · supplier returns are in the lines above
        $stock = [];
        if ($m->return_stock && $customer) {
            foreach ($lines as $l) {
                $cost = round((float) $l->base_qty * (float) $l->unit_cost, 2);
                if ($cost <= 0 || !$l->gl_inventory_account || !$l->gl_cost_of_sales_account) continue;
                $add($stock, $l->gl_inventory_account, $cost, 0);
                $add($stock, $l->gl_cost_of_sales_account, 0, $cost);
            }
        }
        return ['journal' => $rows, 'collection' => $stock, 'collection_label' => 'RETURNED GOODS (AT COST)'];
    }

    /* ---------- stock: + back in (customer return) / − out (return to supplier), base units ---------- */
    private function stockMove(string $no, int $sign): void
    {
        if (!in_array('inventory_qty', $this->cols('m_items'), true)) return;
        foreach (DB::table(self::MD)->where('memo_no', $no)->where('base_qty', '>', 0)->get(['item_id', 'base_qty']) as $l) {
            if (!$l->item_id) continue;
            DB::table('m_items')->where('id', $l->item_id)
                ->update(['inventory_qty' => DB::raw('COALESCE(inventory_qty, 0) + ' . ($sign * (float) $l->base_qty))]);
        }
    }

    /** the invoice's PAID / PARTIAL / UNPAID again: (paid + credit memos) vs (total + debit memos) – only for AR / AP invoices */
    private function settle(int $by, string $side, string $invoiceNo): void
    {
        $tot = $this->memoTotals([$invoiceNo])[$invoiceNo] ?? [];
        if ($side === 'customer') {
            $inv = DB::table(self::SM)->where('added_by', $by)->where('invoice_no', $invoiceNo)->first();
            if (!$inv || !PA::isReceivable($by, $inv->account_code)) return;
            $paid = (float) DB::table('t_rvoucher_detail')->where('invoice_no', $invoiceNo)->sum('sub_total');
            $status = PA::statusFor((float) $inv->grand_total + (float) ($tot['more'] ?? 0), $paid + (float) ($tot['less'] ?? 0));
            DB::table(self::SM)->where('id', $inv->id)->update($this->only(self::SM, ['invoice_status_id' => $status, 'updated_at' => now()]));
            DB::table(self::SD)->where('invoice_no', $invoiceNo)->update($this->only(self::SD, ['invoice_status_id' => $status]));
        } else {
            $inv = DB::table(self::PM)->where('added_by', $by)->where('invoice_no', $invoiceNo)->first();
            if (!$inv || !PA::isPayable($by, $inv->account_code)) return;
            $paid = (float) DB::table('t_pvoucher_detail')->where('ap_invoice_no', $invoiceNo)->sum('amount');
            $status = PA::statusFor((float) $inv->grand_total, $paid + (float) ($tot['less'] ?? 0));
            DB::table(self::PM)->where('id', $inv->id)->update($this->only(self::PM, ['invoice_status_id' => $status, 'updated_at' => now()]));
            DB::table(self::PD)->where('invoice_no', $invoiceNo)->update($this->only(self::PD, ['invoice_status_id' => $status]));
        }
    }

    /** posted memo total that lowers this bill (PayBillController adds it to "paid") */
    public static function lessOn(string $invoiceNo): float
    {
        if (!Schema::hasTable(self::MM)) return 0.0;
        return round((float) DB::table(self::MM)->where('ref_invoice_no', $invoiceNo)->where('status', 'posted')
            ->where(fn ($w) => $w->where('memo_type', 'CM')->orWhere('side', 'supplier'))->sum('total'), 2);
    }
}