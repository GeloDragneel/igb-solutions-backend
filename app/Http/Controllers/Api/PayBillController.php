<?php

namespace App\Http\Controllers\Api;

use App\Models\DeclaredMonthSettings;
use App\Support\PaymentAccounts as PA;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchases / Expenses → PAY BILL (t_pvoucher_master / t_pvoucher_detail)
 *   master.total_amount = amount paid, detail.amount = amount applied to the invoice (ap_invoice_no)
 *   Invoice becomes PARTIAL or PAID; a fully paid For Payment invoice moves back to posted.
 *
 * Purchase Order (type "po", ap_invoice_no = PO number):
 *   nothing received yet → ADVANCE PAYMENT   Dr Advances to Suppliers · Cr Cash/Bank
 *   received (Receive Inventory) → PAYMENT    Dr Accounts Payable     · Cr Cash/Bank
 *   Receive Inventory applies the advances:   Dr Accounts Payable     · Cr Advances to Suppliers
 */
class PayBillController extends SalesController
{
    const IM = 't_purchase_expense_master';
    const ID = 't_purchase_expense_detail';
    const PM = 't_pvoucher_master';
    const PD = 't_pvoucher_detail';
    const FOLDER = 'Pay_Bill';

    private const FILE_RULE = ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx'];

    /** upload to S3 "{folder}/{voucherNo}-{name}", returns the stored name */
    private function upload(Request $request, string $folder, string $voucherNo): ?string
    {
        if (!$request->hasFile('attachment')) return null;
        $file = $request->file('attachment');
        $clean = preg_replace('/[^A-Za-z0-9_\.-]/', '_', $file->getClientOriginalName());
        \Illuminate\Support\Facades\Storage::disk('s3')->putFileAs($folder, $file, "{$voucherNo}-{$clean}");
        return $clean;
    }

    /** stream "{folder}/{voucherNo}-{name}" back to the browser */
    private function streamFile(string $folder, string $voucherNo, ?string $name)
    {
        $name = trim((string) $name);
        if ($name === '') return response()->json(['message' => 'No attachment.'], 404);
        if (preg_match('/^https?:\/\//i', $name)) return response()->json(['url' => $name]);

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = \Illuminate\Support\Facades\Storage::disk('s3');

        foreach (["{$folder}/{$voucherNo}-{$name}", "{$folder}/{$name}"] as $key) {
            if ($disk->exists($key)) return $disk->response($key, $name);
        }
        return response()->json(['message' => 'File not found on storage.'], 404);
    }
    private function invoice(int $by, string $type, string $no): ?object
    {
        if ($type === 'po') {
            $po = DB::table('t_porder_master')->where('added_by', $by)->where('po_number', $no)->first();
            if (!$po) return null;
            $po->invoice_no = $po->po_number;                    // same field names as an invoice
            $po->invoice_status_id = (int) $po->po_status_id;
            $po->transaction_date = $po->po_date ?? null;
            $po->is_po = true;
            return $po;
        }
        if ($type === 'grn') {                                   // Receive Inventory
            $g = DB::table('t_grn_master')->where('receive_by', $by)->where('grn_no', $no)->first();
            if (!$g) return null;
            $g->invoice_no = $g->grn_no;
            $g->transaction_date = $g->grn_date ?? null;
            $g->document_no = $g->document_no ?? $g->grn_no;
            $g->account_code = $g->account_code ?? '21100';     // a receipt is paid against Accounts Payable
            $g->grand_total = $g->grand_total ?? $g->total ?? 0;
            $g->invoice_status_id = (int) ($g->invoice_status_id ?? 0);
            $g->is_grn = true;
            return $g;
        }
        return DB::table(self::IM)->where('added_by', $by)->where('invoice_no', $no)
            ->whereRaw('LOWER(trans_type) = ?', [$type])->first();
    }

    private function vendorCol(): string
    {
        return Schema::hasColumn(self::IM, 'vendor_id') ? 'vendor_id' : 'customer_id';
    }

    private function paid(string $invoiceNo): float
    {
        // + supplier Debit Memos (returns / deductions) on this bill – Banking → Debit Memo
        $memo = class_exists(MemoController::class) ? MemoController::lessOn($invoiceNo) : 0.0;
        return round((float) DB::table(self::PD)->where('ap_invoice_no', $invoiceNo)->sum('amount') + $memo, 2);
    }

    /** paid on a PO = on the PO itself + on its Receive Inventory (so the same goods aren't paid twice) */
    private function paidOn(object $inv): float
    {
        $paid = $this->paid($inv->invoice_no);
        if (!empty($inv->is_po)) {
            $grns = DB::table('t_grn_master')->where('receive_by', $inv->added_by)->where('ref_data', $inv->invoice_no)
                ->where('invoice_status_id', '<>', 5)->pluck('grn_no');
            if ($grns->isNotEmpty()) $paid += (float) DB::table(self::PD)->whereIn('ap_invoice_no', $grns)->sum('amount');
        }
        return round($paid, 2);
    }

    /**
     * Receive Inventory from a PO: what was already paid on the PO (advance, or a payment on the PO)
     * is used up by its receipts in order (first GRN first). Returns the part that lands on this GRN.
     */
    private function grnAdvance(int $by, object $g): float
    {
        $po = trim((string) ($g->ref_data ?? ''));
        if ($po === '') return 0.0;
        $credit = round((float) DB::table(self::PD)->where('ap_invoice_no', $po)->sum('amount'), 2);
        if ($credit <= 0) return 0.0;
        $grns = DB::table('t_grn_master')->where('receive_by', $by)->where('ref_data', $po)->where('invoice_status_id', '<>', 5)
            ->orderBy('id')->get(['id', 'grand_total']);
        foreach ($grns as $x) {
            $use = round(min($credit, max(0, (float) $x->grand_total)), 2);
            if ((int) $x->id === (int) $g->id) return $use;
            $credit = round($credit - $use, 2);
            if ($credit <= 0) return 0.0;
        }
        return 0.0;
    }

    private function isLocked(?int $caid, array $months): bool
    {
        $months = array_values(array_filter($months));
        return $caid && $months && DeclaredMonthSettings::where('ca_id', $caid)->whereIn('declared_month', $months)->exists();
    }

    /** something of this PO was already received (Receive Inventory, not void) */
    private function poReceived(int $by, string $poNumber): bool
    {
        return DB::table('t_grn_master')->where('receive_by', $by)->where('ref_data', $poNumber)->where('invoice_status_id', '<>', 5)->exists();
    }

    /** the client's "Advances to Suppliers" account (by name in Charts of Account), null when there is none */
    public static function advanceAccount(int $by): ?object
    {
        $acc = DB::table('m_charts_of_account')->where('added_by', $by)->get(['account_code', 'account_name']);
        foreach (['/advances?\s*to\s*(suppliers?|vendors?)/i', '/(suppliers?|vendors?)\s*advances?/i', '/advances?\s*payments?/i',
                     '/prepayments?/i', '/prepaid\s*(expenses?|purchases?)?/i'] as $rx) {
            $hit = $acc->first(fn ($a) => preg_match($rx, (string) $a->account_name) && !preg_match('/payable|customer|employee|officer/i', (string) $a->account_name));
            if ($hit) return $hit;
        }
        return null;
    }

    private function settle(object $inv): array
    {
        $paid = $this->paid($inv->invoice_no);
        if (!empty($inv->is_po) || !empty($inv->is_grn)) return [$paid, null];   // a PO / Receive Inventory has no paid / unpaid status
        $status = PA::statusFor((float) $inv->grand_total, $paid);
        $upd = ['invoice_status_id' => $status, 'updated_at' => now()];
        if ($status === PA::statusId('PAID') && strtolower((string) ($inv->record_status ?? '')) === 'billing') $upd['record_status'] = 'posted';
        DB::table(self::IM)->where('id', $inv->id)->update(PA::only(self::IM, $upd));
        DB::table(self::ID)->where('invoice_no', $inv->invoice_no)->update(PA::only(self::ID, ['invoice_status_id' => $status, 'updated_at' => now()]));
        return [$paid, $status];
    }

    /* GET /api/{purchases|expenses}/invoice/{invoiceNo}/payments */
    public function pbShow(Request $request, string $type, string $invoiceNo)
    {
        $by = $this->addedByFor($request);
        $inv = $this->invoice($by, $type, $invoiceNo);
        if (!$inv) return response()->json(['message' => 'Invoice not found.'], 404);

        $paid = $this->paidOn($inv);
        $advance = !empty($inv->is_grn) ? $this->grnAdvance($by, $inv) : 0.0;     // already paid on its PO
        $rows = DB::table(self::PD . ' as D')->join(self::PM . ' as M', 'M.pvoucher_no', '=', 'D.pvoucher_no')
            ->where('D.ap_invoice_no', $inv->invoice_no)->orderByDesc('M.pv_date')->orderByDesc('M.id')
            ->get(array_filter(['M.id', 'M.pvoucher_no', 'M.pv_date', 'M.document_no', 'M.bank', 'M.payment_type', 'M.ref_data', 'D.amount',
                Schema::hasColumn(self::PM, 'attachment') ? 'M.attachment' : null]));

        $isPo = !empty($inv->is_po);
        $received = $isPo && $this->poReceived($by, $inv->invoice_no);
        $adv = $isPo ? self::advanceAccount($by) : null;

        return response()->json([
            'is_po' => $isPo,
            // PO: before receiving = ADVANCE (Dr Advances to Suppliers) · after = PAYMENT of the payable (Dr Accounts Payable)
            'kind' => $isPo ? ($received ? 'payment' : 'advance') : 'payment',
            'advance_account' => $adv ? ['code' => $adv->account_code, 'name' => $adv->account_name] : null,
            'invoice_no' => $inv->invoice_no,
            'document_no' => $inv->document_no,
            'grand_total' => round((float) $inv->grand_total, 2),
            'paid' => $paid,
            'advance_applied' => $advance,
            'po_number' => !empty($inv->is_grn) ? ($inv->ref_data ?: null) : null,
            'balance' => round((float) $inv->grand_total - $advance - $paid, 2),
            'account_code' => $inv->account_code,
            'is_payable' => PA::isPayable($by, $inv->account_code),
            'payments' => $rows->map(fn ($r) => [
                'id' => $r->id, 'pvoucher_no' => $r->pvoucher_no, 'date' => substr((string) $r->pv_date, 0, 10),
                'document_no' => $r->document_no, 'bank' => $r->bank, 'payment_type' => $r->payment_type,
                'ref_data' => $r->ref_data, 'amount' => (float) $r->amount, 'attachment' => $r->attachment ?? null,
            ]),
        ]);
    }

    /* POST /api/{purchases|expenses}/invoice/{invoiceNo}/payments */
    public function pbStore(Request $request, string $type, string $invoiceNo)
    {
        $d = $request->validate([
            'pv_date'      => ['required', 'date'],
            'bank'         => ['required', 'string', 'max:20'],
            'amount'       => ['required', 'numeric', 'gt:0'],
            'payment_type' => ['nullable', 'string', 'max:50'],
            'ref_data'     => ['nullable', 'string', 'max:255'],
            'document_no'  => ['nullable', 'string', 'max:100'],
            'particulars'  => ['nullable', 'string', 'max:1000'],
            'attachment'   => self::FILE_RULE,
        ], ['bank.required' => 'Pick the cash / bank account the money comes from', 'amount.gt' => 'Enter the amount paid', 'attachment.max' => 'Attachment is too big (10 MB max).']);

        $by = $this->addedByFor($request);
        $inv = $this->invoice($by, $type, $invoiceNo);
        if (!$inv) return response()->json(['message' => 'Invoice not found.'], 404);
        if ((int) $inv->invoice_status_id === 5 || preg_match('/void|cancel/i', (string) DB::table('m_invoice_status')->where('id', $inv->invoice_status_id)->value('name'))) {
            return response()->json(['message' => 'This invoice is void / cancelled.'], 422);
        }

        // PO: advance → the "Advances to Suppliers" account · already received → Accounts Payable
        $debitAccount = $inv->account_code ?? null;
        if (!empty($inv->is_grn)) $debitAccount = '21100';             // Receive Inventory → pays the payable
        if (!empty($inv->is_po)) {
            if ((int) $inv->po_status_id === 5) return response()->json(['message' => 'This purchase order is void.'], 422);
            if ($this->poReceived($by, $inv->invoice_no)) {
                $debitAccount = '21100';
            } else {
                $adv = self::advanceAccount($by);
                if (!$adv) return response()->json(['message' => 'Add an "Advances to Suppliers" account (Current Asset) in Charts of Account first.'], 422);
                $debitAccount = $adv->account_code;
            }
        }

        $amount = round((float) $d['amount'], 2);
        $advance = !empty($inv->is_grn) ? $this->grnAdvance($by, $inv) : 0.0;
        $balance = round((float) $inv->grand_total - $advance - $this->paidOn($inv), 2);
        if ($amount > $balance + 0.01) return response()->json(['message' => 'More than the balance (' . number_format($balance, 2) . ').'], 422);
        if ($this->isLocked($this->caidFor($request), [substr($d['pv_date'], 0, 7)])) return response()->json(['message' => 'Declared Month is disabled'], 422);

        do { $no = 'PV-' . date('ymd-his') . random_int(10000, 99999); } while (DB::table(self::PM)->where('pvoucher_no', $no)->exists());
        try {
            $file = $this->upload($request, self::FOLDER, $no);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Attachment upload failed. Please try again.'], 422);
        }

        return DB::transaction(function () use ($by, $d, $inv, $amount, $no, $file, $debitAccount, $advance) {
            $vendorId = (int) ($inv->vendor_id ?? $inv->{$this->vendorCol()} ?? 0);
            $vendor = $vendorId ? DB::table('m_vendor_customer')->where('id', $vendorId)->value('name') : null;
            $ex = (float) ($inv->ex_rate ?? 1) ?: 1;

            DB::table(self::PM)->insert(PA::only(self::PM, [
                'pvoucher_no' => $no, 'pv_date' => $d['pv_date'], 'vendor_id' => $vendorId, 'pay_to' => $vendor,
                'particulars' => $d['particulars'] ?? null, 'total_amount' => $amount, 'total_f_amount' => round($amount / $ex, 4),
                'sub_total' => $amount, 'base_sub_total' => $amount, 'bank' => $d['bank'], 'pv_status' => 1,
                'payment_type' => $d['payment_type'] ?? null, 'ref_data' => $d['ref_data'] ?? null,
                'ap_invoice_no' => $inv->invoice_no, 'document_no' => $d['document_no'] ?? $inv->document_no, 'attachment' => $file,
                'last_update' => now(), 'added_by' => $by, 'created_at' => now(), 'updated_at' => now(),
            ]));
            DB::table(self::PD)->insert(PA::only(self::PD, [
                'pvoucher_no' => $no, 'voucher_date' => $d['pv_date'], 'acc_code' => $debitAccount, 'account_no' => $d['bank'],
                'item_id' => 0, 'ap_invoice_no' => $inv->invoice_no, 'ap_id' => $inv->id, 'po_id' => !empty($inv->is_po) ? (int) $inv->id : 0, 'qty' => 0,
                'f_amount' => round($amount / $ex, 4), 'amount' => $amount, 'ref_data' => $d['ref_data'] ?? null,
                'payment_type' => $d['payment_type'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]));

            $this->settle($inv);
            $left = round((float) $inv->grand_total - $advance - $this->paidOn($inv), 2);
            $what = !empty($inv->is_po) && $debitAccount !== '21100' ? 'advance' : 'bill';
            return response()->json(['pvoucher_no' => $no, 'balance' => $left,
                'message' => $left <= 0.009 ? "{$no} saved – {$what} fully paid" : "{$no} saved – balance " . number_format($left, 2)]);
        });
    }

    /* GET /api/{purchases|expenses}/payments/{pvoucherNo}/attachment */
    public function pbAttachment(Request $request, string $type, string $pvoucherNo)
    {
        $m = DB::table(self::PM)->where('added_by', $this->addedByFor($request))->where('pvoucher_no', $pvoucherNo)->first();
        if (!$m) return response()->json(['message' => 'Payment not found.'], 404);
        return $this->streamFile(self::FOLDER, $m->pvoucher_no, $m->attachment ?? null);
    }

    /* DELETE /api/{purchases|expenses}/payments/{pvoucherNo} */
    public function pbVoid(Request $request, string $type, string $pvoucherNo)
    {
        $by = $this->addedByFor($request);
        $m = DB::table(self::PM)->where('added_by', $by)->where('pvoucher_no', $pvoucherNo)->first();
        if (!$m) return response()->json(['message' => 'Payment not found.'], 404);
        if ($this->isLocked($this->caidFor($request), [substr((string) $m->pv_date, 0, 7)])) return response()->json(['message' => 'Declared Month is disabled'], 422);

        DB::transaction(function () use ($by, $type, $m) {
            $nos = DB::table(self::PD)->where('pvoucher_no', $m->pvoucher_no)->pluck('ap_invoice_no')->filter()->unique();
            DB::table(self::PD)->where('pvoucher_no', $m->pvoucher_no)->delete();
            DB::table(self::PM)->where('id', $m->id)->delete();
            foreach ($nos as $no) if ($inv = $this->invoice($by, $type, $no)) $this->settle($inv);
        });
        return response()->json(['message' => "{$pvoucherNo} removed"]);
    }
}