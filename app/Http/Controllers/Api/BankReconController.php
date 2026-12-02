<?php

namespace App\Http\Controllers\Api;

use App\Models\ChartsOfAccount;
use App\Models\DeclaredMonthSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Aws\Textract\TextractClient;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;

/**
 * Task → Banking → Bank Reconciliation
 *
 * Book side of a bank / cash account = every transaction that hits that account:
 *   rv  Collection (t_rvoucher_master.bank)                    + sub_total
 *   pv  Payment / Pay Bill (t_pvoucher_master.bank)            − total_amount
 *   si  Sales invoice paid straight to it (account_code)       + grand_total      (not VOID / invalid)
 *   ap  Purchase / Expense paid straight from it (account_code) − grand_total     (not VOID / invalid)
 *   gj  General Journal line on it (incl. Petty Cash)          + debit − credit
 * The user ticks what is on the bank statement; when Beginning + cleared + interest − charges = statement balance
 * the reconciliation is done (service charge / interest are posted to the General Journal and count as cleared).
 *
 *   GET    /api/banking/recon?account=             accounts · history · draft · last reconciliation
 *   GET    /api/banking/recon/transactions?account=&to=   not-yet-reconciled transactions up to the statement date
 *   POST   /api/banking/recon                       save for later (finish=false) · reconcile now (finish=true)
 *   GET    /api/banking/recon/{id}                  report: cleared items + still outstanding
 *   DELETE /api/banking/recon/{id}                  discard a draft · undo the LAST reconciliation of the account
 *   POST   /api/banking/recon/statement             read an uploaded passbook / bank statement
 *                                                   (photo / PDF → AWS Textract · CSV / Excel → read directly) → its lines
 */
class BankReconController extends SalesController
{
    private const RC = 't_bank_recon';
    private const RI = 't_bank_recon_item';
    private const GJ = 't_general_journal';

    private function names(int $by)
    {
        return ChartsOfAccount::where('added_by', $by)->pluck('account_name', 'account_code');
    }

    private function postingAccounts(int $by)
    {
        return ChartsOfAccount::where('added_by', $by)->where('root_name', '!=', '0')
            ->orderBy('account_code')->get(['account_code', 'account_name']);
    }

    private function locked(?int $caid, array $months): bool
    {
        $months = array_values(array_filter($months));
        return $caid && $months && DeclaredMonthSettings::where('ca_id', $caid)->whereIn('declared_month', $months)->exists();
    }

    private function hasCol(string $t, string $c): bool
    {
        static $cache = [];
        return $cache["$t.$c"] ??= Schema::hasColumn($t, $c);
    }

    /** every book transaction on $acc up to $to (oldest first) */
    private function bookLines(int $by, string $acc, string $to): array
    {
        $L = [];
        $isVoid = fn ($s) => preg_match('/void|cancel/i', (string) $s);

        if (Schema::hasTable('t_rvoucher_master')) {
            foreach (DB::table('t_rvoucher_master as A')->leftJoin('m_vendor_customer as C', 'C.id', '=', 'A.customer_id')
                ->where('A.added_by', $by)->where('A.bank', $acc)->where('A.rv_date', '<=', $to)
                ->get(['A.id', 'A.rvoucher_no', 'A.rv_date', 'A.sub_total', 'A.rv_status', 'A.document_no', DB::raw("COALESCE(C.name, 'WALK IN') AS party")]) as $r) {
                if ($isVoid($r->rv_status) || !(float) $r->sub_total) continue;
                $L[] = ['key' => "rv:{$r->id}", 'type' => 'Collection', 'date' => substr((string) $r->rv_date, 0, 10),
                    'ref' => (string) $r->rvoucher_no, 'party' => (string) $r->party, 'memo' => (string) ($r->document_no ?? ''), 'amount' => round((float) $r->sub_total, 2)];
            }
        }

        if (Schema::hasTable('t_pvoucher_master')) {
            foreach (DB::table('t_pvoucher_master as A')->leftJoin('m_vendor_customer as V', 'V.id', '=', 'A.vendor_id')
                ->where('A.added_by', $by)->where('A.bank', $acc)->where('A.pv_date', '<=', $to)
                ->get(['A.id', 'A.pvoucher_no', 'A.pv_date', 'A.total_amount', 'A.pv_status', 'A.ref_data', 'A.pay_to', DB::raw('V.name AS vendor')]) as $r) {
                if ($isVoid($r->pv_status) || !(float) $r->total_amount) continue;
                $L[] = ['key' => "pv:{$r->id}", 'type' => 'Payment', 'date' => substr((string) $r->pv_date, 0, 10),
                    'ref' => (string) $r->pvoucher_no, 'party' => (string) ($r->vendor ?: $r->pay_to ?: '—'), 'memo' => (string) ($r->ref_data ?? ''),
                    'amount' => -round((float) $r->total_amount, 2)];
            }
        }

        if (Schema::hasTable('t_sales_invoice_master')) {
            $q = DB::table('t_sales_invoice_master as I')->leftJoin('m_vendor_customer as C', 'C.id', '=', 'I.customer_id')
                ->where('I.added_by', $by)->where('I.account_code', $acc)->where('I.transaction_date', '<=', $to)
                ->where(fn ($w) => $w->whereNull('I.invoice_status_id')->orWhere('I.invoice_status_id', '<>', 5));
            if ($this->hasCol('t_sales_invoice_master', 'trans_type')) $q->where(fn ($w) => $w->whereNull('I.trans_type')->orWhere('I.trans_type', '<>', 'invalid'));
            foreach ($q->get(['I.id', 'I.invoice_no', 'I.document_no', 'I.transaction_date', 'I.grand_total', DB::raw("COALESCE(C.name, 'WALK IN') AS party")]) as $r) {
                if (!(float) $r->grand_total) continue;
                $L[] = ['key' => "si:{$r->id}", 'type' => 'Sales', 'date' => substr((string) $r->transaction_date, 0, 10),
                    'ref' => (string) ($r->document_no ?: $r->invoice_no), 'party' => (string) $r->party, 'memo' => (string) $r->invoice_no,
                    'amount' => round((float) $r->grand_total, 2)];
            }
        }

        if (Schema::hasTable('t_purchase_expense_master')) {
            $q = DB::table('t_purchase_expense_master as I')->leftJoin('m_vendor_customer as V', 'V.id', '=', 'I.vendor_id')
                ->where('I.added_by', $by)->where('I.account_code', $acc)->where('I.transaction_date', '<=', $to)
                ->where(fn ($w) => $w->whereNull('I.invoice_status_id')->orWhere('I.invoice_status_id', '<>', 5));
            if ($this->hasCol('t_purchase_expense_master', 'record_status')) $q->where(fn ($w) => $w->whereNull('I.record_status')->orWhere('I.record_status', '<>', 'invalid'));
            foreach ($q->get(['I.id', 'I.invoice_no', 'I.document_no', 'I.transaction_date', 'I.grand_total', 'I.trans_type', DB::raw("COALESCE(V.name, '—') AS party")]) as $r) {
                if (!(float) $r->grand_total) continue;
                $L[] = ['key' => "ap:{$r->id}", 'type' => strtolower((string) $r->trans_type) === 'expenses' ? 'Expense' : 'Purchase',
                    'date' => substr((string) $r->transaction_date, 0, 10), 'ref' => (string) ($r->document_no ?: $r->invoice_no),
                    'party' => (string) $r->party, 'memo' => (string) $r->invoice_no, 'amount' => -round((float) $r->grand_total, 2)];
            }
        }

        if (Schema::hasTable(self::GJ)) {
            foreach (DB::table(self::GJ)->where('added_by', $by)->where('account_code', $acc)->where('transaction_date', '<=', $to)
                ->get(['id', 'jv_no', 'transaction_date', 'debit', 'credit', 'remarks']) as $r) {
                $amt = round((float) $r->debit - (float) $r->credit, 2);
                if (!$amt) continue;
                $L[] = ['key' => "gj:{$r->id}", 'type' => 'Journal', 'date' => substr((string) $r->transaction_date, 0, 10),
                    'ref' => (string) $r->jv_no, 'party' => '', 'memo' => (string) ($r->remarks ?? ''), 'amount' => $amt];
            }
        }

        usort($L, fn ($a, $b) => [$a['date'], $a['key']] <=> [$b['date'], $b['key']]);
        return $L;
    }

    /** keys already reconciled (done) on this account – optionally only by reconciliations up to $uptoId */
    private function doneKeys(int $by, string $acc, ?int $uptoId = null): array
    {
        return DB::table(self::RI . ' as I')->join(self::RC . ' as R', 'R.id', '=', 'I.recon_id')
            ->where('R.added_by', $by)->where('R.account_code', $acc)->where('R.status', 'done')
            ->when($uptoId, fn ($q) => $q->where('R.id', '<=', $uptoId))
            ->pluck('I.item_key')->flip()->all();
    }

    private function reconRow(object $r, $names): array
    {
        return [
            'id' => (int) $r->id, 'account_code' => $r->account_code, 'account_name' => $names[$r->account_code] ?? '',
            'statement_date' => substr((string) $r->statement_date, 0, 10),
            'beginning_balance' => (float) $r->beginning_balance, 'statement_balance' => (float) $r->statement_balance,
            'cleared_deposits' => (float) $r->cleared_deposits, 'cleared_payments' => (float) $r->cleared_payments,
            'charge_amount' => (float) $r->charge_amount, 'charge_account' => $r->charge_account, 'charge_date' => $r->charge_date ? substr((string) $r->charge_date, 0, 10) : null,
            'interest_amount' => (float) $r->interest_amount, 'interest_account' => $r->interest_account, 'interest_date' => $r->interest_date ? substr((string) $r->interest_date, 0, 10) : null,
            'status' => $r->status, 'jv_no' => $r->jv_no,
            'finished_at' => $r->finished_at ? (string) $r->finished_at : null,
            'items' => (int) DB::table(self::RI)->where('recon_id', $r->id)->count(),
        ];
    }

    /* GET /api/banking/recon?account=11102 */
    public function index(Request $request)
    {
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json(['accounts' => [], 'all_accounts' => []]);
        $all = $this->postingAccounts($by);
        $cash = $all->filter(fn ($a) => str_starts_with((string) $a->account_code, '1'))->values()
            ->map(fn ($a) => ['account_code' => (string) $a->account_code, 'account_name' => $a->account_name,
                'suggested' => (bool) preg_match('/cash|bank|check|checking|savings|current account|deposit/i', (string) $a->account_name)])
            ->sortBy([fn ($a, $b) => $b['suggested'] <=> $a['suggested'], fn ($a, $b) => strcmp($a['account_code'], $b['account_code'])])->values();

        $out = ['accounts' => $cash, 'all_accounts' => $all];
        $acc = (string) $request->query('account', '');
        if ($acc !== '') {
            $names = $this->names($by);
            $list = DB::table(self::RC)->where('added_by', $by)->where('account_code', $acc)->orderByDesc('statement_date')->orderByDesc('id')->get();
            $draft = $list->firstWhere('status', 'draft');
            $last = $list->firstWhere('status', 'done');
            $out += [
                'history' => $list->map(fn ($r) => $this->reconRow($r, $names))->values(),
                'draft' => $draft ? $this->reconRow($draft, $names) + ['cleared' => DB::table(self::RI)->where('recon_id', $draft->id)->pluck('item_key')] : null,
                'last' => $last ? $this->reconRow($last, $names) : null,
            ];
        }
        return response()->json($out);
    }

    /* GET /api/banking/recon/transactions?account=&to=2026-11-30 */
    public function transactions(Request $request)
    {
        $d = $request->validate(['account' => ['required', 'string', 'max:20'], 'to' => ['required', 'date']]);
        $by = (int) $this->addedByFor($request);
        $done = $this->doneKeys($by, $d['account']);
        $lines = array_values(array_filter($this->bookLines($by, $d['account'], substr($d['to'], 0, 10)), fn ($l) => !isset($done[$l['key']])));
        return response()->json($lines);
    }

    /* POST /api/banking/recon */
    public function save(Request $request)
    {
        $d = $request->validate([
            'account'           => ['required', 'string', 'max:20'],
            'statement_date'    => ['required', 'date'],
            'statement_balance' => ['required', 'numeric'],
            'beginning_balance' => ['nullable', 'numeric'],
            'cleared'           => ['present', 'array'], 'cleared.*' => ['string', 'max:40'],
            'charge_amount'     => ['nullable', 'numeric', 'min:0'], 'charge_account' => ['nullable', 'string', 'max:20'], 'charge_date' => ['nullable', 'date'],
            'interest_amount'   => ['nullable', 'numeric', 'min:0'], 'interest_account' => ['nullable', 'string', 'max:20'], 'interest_date' => ['nullable', 'date'],
            'finish'            => ['nullable', 'boolean'],
        ]);
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json(['message' => 'No client account selected.'], 422);
        $acc = $d['account'];
        $to = substr($d['statement_date'], 0, 10);
        $finish = (bool) ($d['finish'] ?? false);
        $charge = round((float) ($d['charge_amount'] ?? 0), 2);
        $interest = round((float) ($d['interest_amount'] ?? 0), 2);
        if ($charge > 0 && empty($d['charge_account'])) return response()->json(['message' => 'Pick the account for the service charge (e.g. Bank Charges).'], 422);
        if ($interest > 0 && empty($d['interest_account'])) return response()->json(['message' => 'Pick the account for the interest earned (e.g. Interest Income).'], 422);

        $last = DB::table(self::RC)->where('added_by', $by)->where('account_code', $acc)->where('status', 'done')->orderByDesc('statement_date')->orderByDesc('id')->first();
        if ($last && $to < substr((string) $last->statement_date, 0, 10)) {
            return response()->json(['message' => 'The statement date is before the last reconciliation (' . substr((string) $last->statement_date, 0, 10) . ').'], 422);
        }
        $begin = $last ? (float) $last->statement_balance : round((float) ($d['beginning_balance'] ?? 0), 2);

        // only real, not-yet-reconciled transactions up to the statement date
        $done = $this->doneKeys($by, $acc);
        $want = array_flip($d['cleared']);
        $picked = array_values(array_filter($this->bookLines($by, $acc, $to), fn ($l) => isset($want[$l['key']]) && !isset($done[$l['key']])));
        $dep = round(array_sum(array_map(fn ($l) => max($l['amount'], 0), $picked)), 2);
        $pay = round(array_sum(array_map(fn ($l) => max(-$l['amount'], 0), $picked)), 2);
        $clearedBal = round($begin + $dep - $pay + $interest - $charge, 2);
        $diff = round((float) $d['statement_balance'] - $clearedBal, 2);

        if ($finish) {
            if (abs($diff) >= 0.01) return response()->json(['message' => 'Difference is ' . number_format($diff, 2) . ' – it must be 0.00 to reconcile.'], 422);
            $months = array_filter([$charge > 0 ? substr($d['charge_date'] ?? $to, 0, 7) : null, $interest > 0 ? substr($d['interest_date'] ?? $to, 0, 7) : null]);
            if ($months && $this->locked($this->caidFor($request), $months)) return response()->json(['message' => 'Declared Month is disabled (service charge / interest month is locked).'], 422);
        }

        return DB::transaction(function () use ($request, $by, $acc, $to, $d, $finish, $charge, $interest, $begin, $dep, $pay, $picked, $diff) {
            $row = [
                'statement_date' => $to, 'beginning_balance' => $begin, 'statement_balance' => round((float) $d['statement_balance'], 2),
                'cleared_deposits' => $dep, 'cleared_payments' => $pay,
                'charge_amount' => $charge, 'charge_account' => $d['charge_account'] ?? null, 'charge_date' => $charge > 0 ? ($d['charge_date'] ?? $to) : null,
                'interest_amount' => $interest, 'interest_account' => $d['interest_account'] ?? null, 'interest_date' => $interest > 0 ? ($d['interest_date'] ?? $to) : null,
                'employee_id' => $request->user()->employee_id ?? null, 'updated_at' => now(),
            ];
            $draft = DB::table(self::RC)->where('added_by', $by)->where('account_code', $acc)->where('status', 'draft')->first();
            if ($draft) {
                DB::table(self::RC)->where('id', $draft->id)->update($row);
                $id = (int) $draft->id;
            } else {
                $id = DB::table(self::RC)->insertGetId($row + ['added_by' => $by, 'account_code' => $acc, 'status' => 'draft', 'created_at' => now()]);
            }

            DB::table(self::RI)->where('recon_id', $id)->delete();
            $now = now();
            $items = array_map(fn ($l) => ['recon_id' => $id, 'added_by' => $by, 'account_code' => $acc, 'item_key' => $l['key'],
                'txn_date' => $l['date'], 'reference' => mb_substr($l['ref'], 0, 100), 'amount' => $l['amount'], 'created_at' => $now, 'updated_at' => $now], $picked);
            foreach (array_chunk($items, 500) as $chunk) DB::table(self::RI)->insert($chunk);

            if (!$finish) return response()->json(['id' => $id, 'message' => 'Saved for later', 'difference' => $diff]);

            // service charge / interest → General Journal (and cleared, since they are on the statement)
            $jv = null;
            if ($charge > 0 || $interest > 0) {
                $p = 'BRC-' . date('ymd') . '-';
                $n = DB::table(self::GJ)->where('jv_no', 'like', $p . '%')->distinct()->count('jv_no') + 1;
                do { $jv = $p . str_pad((string) $n++, 3, '0', STR_PAD_LEFT); } while (DB::table(self::GJ)->where('jv_no', $jv)->exists());
                $emp = $request->user()->employee_id ?? null;
                $gj = function ($code, $dr, $cr, $date, $remarks) use ($by, $jv, $emp) {
                    return DB::table(self::GJ)->insertGetId([
                        'jv_no' => $jv, 'account_code' => $code, 'subsidiary' => null, 'debit' => $dr, 'credit' => $cr,
                        'remarks' => $remarks, 'transaction_date' => $date, 'declared_month' => substr($date, 0, 7),
                        'added_by' => $by, 'employee_id' => $emp, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                };
                if ($charge > 0) {
                    $date = substr($d['charge_date'] ?? $to, 0, 10);
                    $gj($d['charge_account'], $charge, 0, $date, 'Bank service charge');
                    $bankId = $gj($acc, 0, $charge, $date, 'Bank service charge');
                    DB::table(self::RI)->insert(['recon_id' => $id, 'added_by' => $by, 'account_code' => $acc, 'item_key' => "gj:{$bankId}",
                        'txn_date' => $date, 'reference' => $jv, 'amount' => -$charge, 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($interest > 0) {
                    $date = substr($d['interest_date'] ?? $to, 0, 10);
                    $bankId = $gj($acc, $interest, 0, $date, 'Interest earned');
                    $gj($d['interest_account'], 0, $interest, $date, 'Interest earned');
                    DB::table(self::RI)->insert(['recon_id' => $id, 'added_by' => $by, 'account_code' => $acc, 'item_key' => "gj:{$bankId}",
                        'txn_date' => $date, 'reference' => $jv, 'amount' => $interest, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            DB::table(self::RC)->where('id', $id)->update(['status' => 'done', 'jv_no' => $jv, 'finished_at' => now()]);
            return response()->json(['id' => $id, 'message' => 'Reconciled' . ($jv ? " · journal {$jv} posted" : '')]);
        });
    }

    /* GET /api/banking/recon/{id}   report */
    public function report(Request $request, int $id)
    {
        $by = (int) $this->addedByFor($request);
        $r = DB::table(self::RC)->where('added_by', $by)->where('id', $id)->first();
        if (!$r) return response()->json(['message' => 'Reconciliation not found.'], 404);
        $names = $this->names($by);
        $to = substr((string) $r->statement_date, 0, 10);

        $book = collect($this->bookLines($by, $r->account_code, $to))->keyBy('key');
        // the service charge / interest entry made by this reconciliation is not part of the book side "before adjustments"
        $ownGj = $r->jv_no ? DB::table(self::GJ)->where('added_by', $by)->where('jv_no', $r->jv_no)->pluck('id')->map(fn ($x) => "gj:{$x}")->flip()->all() : [];
        $cleared = DB::table(self::RI)->where('recon_id', $id)->orderBy('txn_date')->get()
            ->map(fn ($i) => ($book[$i->item_key] ?? ['key' => $i->item_key, 'type' => '', 'date' => substr((string) $i->txn_date, 0, 10), 'ref' => $i->reference, 'party' => '', 'memo' => '']) + ['amount' => (float) $i->amount])
            ->values();
        // still outstanding as of the statement date: not cleared by this or an earlier reconciliation
        $done = $r->status === 'done' ? $this->doneKeys($by, $r->account_code, (int) $r->id) : $this->doneKeys($by, $r->account_code) + $cleared->pluck('key')->flip()->all();
        $outstanding = $book->filter(fn ($l) => !isset($done[$l['key']]))->values();

        // book balance per books (before this reconciliation's adjustments), as of the statement date:
        //   beginning balance of the account (t_beg_balance_accounts, latest month on / before the statement) + every transaction after it
        $begMonth = null;
        $begAmt = 0.0;
        if (Schema::hasTable('t_beg_balance_accounts')) {
            $begMonth = DB::table('t_beg_balance_accounts')->where('added_by', $by)->where('account_code', $r->account_code)
                ->where('declared_month', '<=', substr($to, 0, 7))->max('declared_month');
            if ($begMonth) {
                $begAmt = (float) DB::table('t_beg_balance_accounts')->where('added_by', $by)->where('account_code', $r->account_code)
                    ->where('declared_month', $begMonth)->sum(DB::raw('assets_expenses - liability_equity_income'));
            }
        }
        $after = $begMonth ? $begMonth . '-01' : '0000-00-00';
        $bookUnadj = round($begAmt + $book->filter(fn ($l) => !isset($ownGj[$l['key']]) && $l['date'] >= $after)->sum('amount'), 2);

        return response()->json([
            'recon' => $this->reconRow($r, $names),
            'cleared' => $cleared,
            'outstanding' => $outstanding->filter(fn ($l) => !isset($ownGj[$l['key']]))->values(),
            'book_balance' => $bookUnadj,                            // per books, before the service charge / interest of this reconciliation
            'book_beginning' => ['month' => $begMonth, 'amount' => round($begAmt, 2)],
        ]);
    }

    /* DELETE /api/banking/recon/{id}   draft → discarded · done → undone (only the last one of the account) */
    public function destroy(Request $request, int $id)
    {
        $by = (int) $this->addedByFor($request);
        $r = DB::table(self::RC)->where('added_by', $by)->where('id', $id)->first();
        if (!$r) return response()->json(['message' => 'Reconciliation not found.'], 404);

        if ($r->status === 'done') {
            $last = DB::table(self::RC)->where('added_by', $by)->where('account_code', $r->account_code)->where('status', 'done')
                ->orderByDesc('statement_date')->orderByDesc('id')->value('id');
            if ((int) $last !== (int) $r->id) return response()->json(['message' => 'Only the last reconciliation of this account can be undone.'], 422);
            if ($r->jv_no) {
                $month = DB::table(self::GJ)->where('added_by', $by)->where('jv_no', $r->jv_no)->value('declared_month');
                if ($month && $this->locked($this->caidFor($request), [$month])) return response()->json(['message' => 'Declared Month is disabled (the service charge / interest entry is in a locked month).'], 422);
            }
        }

        DB::transaction(function () use ($by, $r) {
            if ($r->status === 'done' && $r->jv_no) DB::table(self::GJ)->where('added_by', $by)->where('jv_no', $r->jv_no)->delete();
            DB::table(self::RI)->where('recon_id', $r->id)->delete();
            DB::table(self::RC)->where('id', $r->id)->delete();
        });
        return response()->json(['message' => $r->status === 'done' ? 'Reconciliation undone' : 'Draft discarded']);
    }

    /* =====================================================================
       Passbook / bank statement upload → lines { date, description, amount (+ in · − out · null = unknown), balance }
       ===================================================================== */
    public function statement(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:15360', 'mimes:jpg,jpeg,png,pdf,csv,txt,xlsx,xls']],
            ['file.mimes' => 'Upload a photo (JPG / PNG), a PDF, or a CSV / Excel file of the statement.']);
        $by = (int) $this->addedByFor($request);
        if (!$by) return response()->json(['message' => 'No client account selected.'], 422);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        try {
            $rows = in_array($ext, ['csv', 'txt', 'xlsx', 'xls'], true)
                ? $this->sheetLines($file->getRealPath(), $ext)
                : $this->ocrLines($file, $by, $ext);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Could not read the statement: ' . $e->getMessage()], 422);
        }

        $lines = $this->stmtSigns($rows);
        $withBal = array_values(array_filter($lines, fn ($l) => $l['balance'] !== null));
        $txns = array_values(array_filter($lines, fn ($l) => $l['amount'] !== null || $l['abs'] !== null));
        return response()->json([
            'lines' => $txns,
            'beginning_balance' => $lines[0]['opening'] ?? null,
            'ending_balance' => $withBal ? end($withBal)['balance'] : null,
            'ending_date' => $txns ? max(array_column($txns, 'date')) : null,
            'count' => count($txns),
        ]);
    }

    /** photo / PDF → text rows (words grouped by their line on the page) */
    private function ocrLines($file, int $by, string $ext): array
    {
        $c = config('filesystems.disks.s3');
        $tx = new TextractClient(['version' => 'latest', 'region' => $c['region'],
            'credentials' => ['key' => $c['key'], 'secret' => $c['secret']], 'http' => ['verify' => $c['http']['verify'] ?? true]]);
        $key = 'Bank_Statements/' . $by . '-' . Str::random(16) . '.' . $ext;
        Storage::disk('s3')->putFileAs('Bank_Statements', $file, basename($key));
        $bucket = $c['bucket'];
        try {
            $blocks = [];
            try {
                $blocks = $tx->detectDocumentText(['Document' => ['S3Object' => ['Bucket' => $bucket, 'Name' => $key]]])['Blocks'] ?? [];
            } catch (\Aws\Textract\Exception\TextractException $e) {
                if (!in_array($e->getAwsErrorCode(), ['UnsupportedDocumentException', 'DocumentTooLargeException', 'InvalidParameterException'], true)) throw $e;
                @set_time_limit(180);                                       // multi-page PDF → the slow job
                $job = $tx->startDocumentTextDetection(['DocumentLocation' => ['S3Object' => ['Bucket' => $bucket, 'Name' => $key]]])['JobId'];
                $tries = 0;
                do { sleep(1); $res = $tx->getDocumentTextDetection(['JobId' => $job]); } while ($res['JobStatus'] === 'IN_PROGRESS' && ++$tries < 150);
                if ($res['JobStatus'] !== 'SUCCEEDED') throw new \RuntimeException('reading took too long, please try again');
                $blocks = $res['Blocks'] ?? [];
                for ($next = $res['NextToken'] ?? null; $next; $next = $res['NextToken'] ?? null) {
                    $res = $tx->getDocumentTextDetection(['JobId' => $job, 'NextToken' => $next]);
                    $blocks = array_merge($blocks, $res['Blocks'] ?? []);
                }
            }
        } finally {
            try { Storage::disk('s3')->delete($key); } catch (\Throwable $e) { /* ignore */ }
        }

        // words → rows: same page, about the same height on the page
        $byPage = [];
        foreach ($blocks as $b) {
            if (($b['BlockType'] ?? '') !== 'WORD' || !isset($b['Geometry']['BoundingBox'])) continue;
            $bb = $b['Geometry']['BoundingBox'];
            $byPage[$b['Page'] ?? 1][] = ['t' => $bb['Top'], 'l' => $bb['Left'], 'h' => $bb['Height'], 'x' => $b['Text']];
        }
        ksort($byPage);
        $out = [];
        foreach ($byPage as $words) {
            usort($words, fn ($a, $b) => $a['t'] <=> $b['t']);
            $rows = [];
            foreach ($words as $w) {
                $last = count($rows) - 1;
                if ($last >= 0 && abs($rows[$last]['t'] - $w['t']) <= max($rows[$last]['h'], $w['h']) * 0.6) $rows[$last]['w'][] = $w;
                else $rows[] = ['t' => $w['t'], 'h' => $w['h'], 'w' => [$w]];
            }
            foreach ($rows as $r) {
                usort($r['w'], fn ($a, $b) => $a['l'] <=> $b['l']);
                $out[] = ['text' => implode(' ', array_column($r['w'], 'x'))];
            }
        }
        return $out;
    }

    /** CSV / Excel → rows; uses the header (Date · Description · Debit/Withdrawal · Credit/Deposit · Amount · Balance) when there is one */
    private function sheetLines(string $path, string $ext): array
    {
        $reader = IOFactory::createReader($ext === 'xls' ? 'Xls' : ($ext === 'xlsx' ? 'Xlsx' : 'Csv'));
        $reader->setReadDataOnly(true);
        $grid = $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);

        $find = fn (array $cells, string $re) => array_key_first(array_filter($cells, fn ($c) => preg_match($re, strtolower(trim((string) $c)))));
        foreach ($grid as $i => $cells) {
            $date = $find($cells, '/^(transaction |posting |value )?date$|^date/');
            if ($date === null) continue;
            $col = [
                'date' => $date,
                'desc' => $find($cells, '/descr|particular|detail|remark|narrat|transaction$|memo|reference/'),
                'out' => $find($cells, '/debit|withdraw|^dr$|payment|check/'),
                'in' => $find($cells, '/credit|deposit|^cr$/'),
                'amt' => $find($cells, '/^amount/'),
                'bal' => $find($cells, '/balance/'),
            ];
            if ($col['out'] === null && $col['in'] === null && $col['amt'] === null && $col['bal'] === null) continue;
            $out = [];
            foreach (array_slice($grid, $i + 1) as $r) {
                $d = $r[$col['date']] ?? null;
                $date = is_numeric($d) && $d > 20000 ? XlDate::excelToDateTimeObject((float) $d)->format('Y-m-d') : $this->stmtDate((string) $d);
                if (!$date) continue;
                $num = fn ($k) => $col[$k] === null ? null : $this->stmtNum((string) ($r[$col[$k]] ?? ''));
                $amt = null;
                if (($v = $num('in')) !== null && abs($v) > 0) $amt = abs($v);
                if (($v = $num('out')) !== null && abs($v) > 0) $amt = -abs($v);
                if ($amt === null && ($v = $num('amt')) !== null) $amt = $v;
                $out[] = ['date' => $date, 'text' => (string) ($col['desc'] !== null ? ($r[$col['desc']] ?? '') : ''), 'amount' => $amt, 'balance' => $num('bal'), 'structured' => true];
            }
            return $out;
        }
        // no header → read each row as a text line
        return array_map(fn ($r) => ['text' => implode('  ', array_map(fn ($c) => (string) $c, array_filter($r, fn ($c) => $c !== null && $c !== '')))], $grid);
    }

    private function stmtNum(string $s): ?float
    {
        $s = trim($s);
        if ($s === '' || !preg_match('/\d/', $s)) return null;
        $neg = str_starts_with($s, '(') || str_ends_with($s, '-') || str_starts_with($s, '-');
        $v = (float) preg_replace('/[^\d.]/', '', $s);
        return $neg ? -$v : $v;
    }

    /** 11/03/2026 · 11/03/26 · 2026-11-03 · 03-Nov-26 · 03 Nov 2026 · Nov 03, 2026 → Y-m-d (mm/dd first, dd/mm when the first number is over 12) */
    private function stmtDate(string $s): ?string
    {
        $M = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $y = fn ($v) => strlen($v) === 2 ? 2000 + (int) $v : (int) $v;
        $ok = fn ($Y, $m, $d) => checkdate($m, $d, $Y) ? sprintf('%04d-%02d-%02d', $Y, $m, $d) : null;
        if (preg_match('/\b(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})\b/', $s, $m)) return $ok((int) $m[1], (int) $m[2], (int) $m[3]);
        if (preg_match('/\b(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})\b/', $s, $m)) {
            [$a, $b] = [(int) $m[1], (int) $m[2]];
            return $a > 12 ? $ok($y($m[3]), $b, $a) : $ok($y($m[3]), $a, $b);
        }
        if (preg_match('/\b(\d{1,2})[\s\-]?(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?[\s\-,]*(\d{2,4})\b/i', $s, $m)) return $ok($y($m[3]), $M[strtolower($m[2])], (int) $m[1]);
        if (preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+(\d{1,2}),?\s+(\d{2,4})\b/i', $s, $m)) return $ok($y($m[3]), $M[strtolower($m[1])], (int) $m[2]);
        return null;
    }

    /** rows → statement lines; the sign comes from the running balance, else from words like DEP / W/D / CHK / INT / SC */
    private function stmtSigns(array $rows): array
    {
        $in = '/\b(dep|deposit|cr|credit|int|interest|cm|inward|transfer in|fund transfer cr)\b/i';
        $out = '/\b(wd|w\/d|withdraw\w*|chk|check|cheque|dr|debit|sc|service|charge|fee|dm|atm|pos|tax|wtax)\b/i';
        $prev = null;
        $opening = null;
        $res = [];
        foreach ($rows as $r) {
            $text = (string) ($r['text'] ?? '');
            if (!empty($r['structured'])) {
                $date = $r['date'];
                $amount = $r['amount'];
                $abs = $amount !== null ? abs($amount) : null;
                $bal = $r['balance'];
                $desc = trim($text);
            } else {
                $date = $this->stmtDate($text);
                if (!$date) {
                    // "BALANCE FORWARD 100,000.00" before the first transaction
                    if ($prev === null && preg_match('/bal(ance)?\s*(fwd|forward|brought|b\/f)|beginning|opening/i', $text)
                        && preg_match_all('/\(?-?\d{1,3}(?:,\d{3})*\.\d{2}\)?-?|\(?-?\d+\.\d{2}\)?-?/', $text, $mm) && $mm[0]) {
                        $prev = $opening = $this->stmtNum(end($mm[0]));
                    }
                    continue;
                }
                // drop the date text, then read the amounts (2 decimals)
                $rest = preg_replace('/\b\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}\b|\b\d{1,2}[-\/.]\d{1,2}[-\/.]\d{2,4}\b|\b\d{1,2}[\s\-]?(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?[\s\-,]*\d{2,4}\b|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2},?\s+\d{2,4}\b/i', ' ', $text, 1);
                preg_match_all('/\(?-?\d{1,3}(?:,\d{3})*\.\d{2}\)?-?|\(?-?\d+\.\d{2}\)?-?/', $rest, $mm);
                $nums = array_map(fn ($x) => $this->stmtNum($x), $mm[0]);
                if (!$nums) continue;
                $bal = count($nums) >= 2 ? end($nums) : null;
                $raw = count($nums) >= 2 ? $nums[count($nums) - 2] : $nums[0];
                $abs = abs($raw);
                $amount = $raw < 0 ? -$abs : null;                           // (1,000.00) / 1,000.00- = money out
                $desc = trim(preg_replace('/\s+/', ' ', preg_replace('/\(?-?\d{1,3}(?:,\d{3})*\.\d{2}\)?-?|\(?-?\d+\.\d{2}\)?-?/', ' ', $rest)));
            }
            if ($amount === null && $abs !== null) {
                if ($bal !== null && $prev !== null && abs(abs($bal - $prev) - $abs) < 0.011) $amount = $bal >= $prev ? $abs : -$abs;
                elseif (preg_match($out, $desc)) $amount = -$abs;
                elseif (preg_match($in, $desc)) $amount = $abs;
            }
            if ($bal !== null && $prev === null && $amount !== null) $opening = round($bal - $amount, 2);
            if ($bal !== null) $prev = $bal;
            if ($abs === null && $amount === null) continue;
            $res[] = ['date' => $date, 'description' => mb_substr($desc, 0, 120), 'amount' => $amount !== null ? round($amount, 2) : null,
                'abs' => round($abs ?? abs($amount), 2), 'balance' => $bal !== null ? round($bal, 2) : null, 'opening' => $opening];
        }
        foreach ($res as &$l) $l['opening'] = $opening;
        return $res;
    }
}