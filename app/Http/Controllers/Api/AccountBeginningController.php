<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Setup → Chart of Accounts → Beginning Balances   (t_beg_balance_accounts)
 *   assets_expenses          = Debit
 *   liability_equity_income  = Credit
 * The reports (Trial Balance, General Ledger …) already read this table.
 * Extends SalesController only to reuse addedByFor() / caidFor() / lockedMessage().
 *
 * routes/api.php (inside the auth group, next to the /accounts routes):
 *   Route::get('/accounts/beginning', [AccountBeginningController::class, 'index']);
 *   Route::post('/accounts/beginning', [AccountBeginningController::class, 'save']);
 */
class AccountBeginningController extends SalesController
{
    private const T = 't_beg_balance_accounts';

    /* GET /api/accounts/beginning?month=2026-01  → the months that have balances + the rows of that month */
    public function index(Request $request)
    {
        $d = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json(['months' => [], 'month' => null, 'rows' => []]);

        $months = DB::table(self::T)->where('added_by', $addedBy)
            ->distinct()->orderByDesc('declared_month')->pluck('declared_month')->values();
        $month = $d['month'] ?? ($months[0] ?? null);

        $rows = $month ? DB::table(self::T)->where('added_by', $addedBy)->where('declared_month', $month)
            ->groupBy('account_code')
            ->selectRaw('account_code, SUM(assets_expenses) AS debit, SUM(liability_equity_income) AS credit')
            ->get()
            ->map(fn ($r) => ['account_code' => (string) $r->account_code, 'debit' => round((float) $r->debit, 4), 'credit' => round((float) $r->credit, 4)])
            ->values() : collect();

        return response()->json(['months' => $months, 'month' => $month, 'rows' => $rows]);
    }

    /* POST /api/accounts/beginning  { month, rows: [{ account_code, debit, credit }] }
       replaces the balances of that month (accounts left at 0 are removed) */
    public function save(Request $request)
    {
        $d = $request->validate([
            'month'                => ['required', 'date_format:Y-m'],
            'rows'                 => ['present', 'array'],
            'rows.*.account_code'  => ['required', 'string', 'max:20'],
            'rows.*.debit'         => ['nullable', 'numeric', 'min:0'],
            'rows.*.credit'        => ['nullable', 'numeric', 'min:0'],
        ]);
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);

        if ($msg = $this->lockedMessage($this->caidFor($request), ['Declared Month' => $d['month']])) {
            return response()->json(['message' => $msg], 422);
        }

        // one row per account; only accounts of this client
        $valid = DB::table('m_charts_of_account')->where('added_by', $addedBy)->pluck('account_code')->map(fn ($c) => (string) $c)->flip();
        $byCode = [];
        foreach ($d['rows'] as $r) {
            $code = trim((string) $r['account_code']);
            if ($code === '' || ($valid->count() && !isset($valid[$code]))) continue;
            $byCode[$code] = [
                'debit'  => round((float) ($byCode[$code]['debit'] ?? 0) + (float) ($r['debit'] ?? 0), 4),
                'credit' => round((float) ($byCode[$code]['credit'] ?? 0) + (float) ($r['credit'] ?? 0), 4),
            ];
        }

        $now = now();
        $insert = [];
        foreach ($byCode as $code => $v) {
            if (abs($v['debit']) < 0.00005 && abs($v['credit']) < 0.00005) continue;
            $insert[] = [
                'account_code' => $code, 'declared_month' => $d['month'],
                'assets_expenses' => $v['debit'], 'liability_equity_income' => $v['credit'],
                'added_by' => $addedBy, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($addedBy, $d, $insert) {
            DB::table(self::T)->where('added_by', $addedBy)->where('declared_month', $d['month'])->delete();
            foreach (array_chunk($insert, 500) as $chunk) DB::table(self::T)->insert($chunk);
        });

        $dr = array_sum(array_column($insert, 'assets_expenses'));
        $cr = array_sum(array_column($insert, 'liability_equity_income'));
        return response()->json([
            'message' => 'Beginning balances saved (' . count($insert) . ' account' . (count($insert) === 1 ? '' : 's') . ').',
            'debit' => round($dr, 2), 'credit' => round($cr, 2),
        ]);
    }
}
