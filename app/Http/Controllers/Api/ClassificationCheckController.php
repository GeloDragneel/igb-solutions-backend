<?php

namespace App\Http\Controllers\Api;

use App\Models\UserClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Classification bracket check (m_classification.sales_min / sales_max)
 *   annual gross sales = posted sales of this year, all branches / logins of the client, void excluded
 *                        (net of VAT + VAT exempt + zero rated – same as VAT Summary "Total Sales")
 *   sales ≥ sales_max of the client's classification → must move up (the client owner is forced, staff get a banner)
 *
 * routes/api.php (inside auth:sanctum):
 *   use App\Http\Controllers\Api\ClassificationCheckController;
 *   Route::get('/classification-check', [ClassificationCheckController::class, 'ccMine']);
 *   Route::post('/classification-check', [ClassificationCheckController::class, 'ccUpdate']);
 *   Route::get('/classification-check/all', [ClassificationCheckController::class, 'ccAll']);
 *   Route::get('/my-compliance', [ClassificationCheckController::class, 'ccCompliance']);
 */
class ClassificationCheckController extends SalesController
{
    private const CC_VOID = 5;

    /** brackets in order (only the ones with sales_min / sales_max filled) */
    private function ccBrackets()
    {
        return DB::table('m_classification')->orderBy('sort_order')->orderBy('sales_min')
            ->get(['id', 'name', 'sales_min', 'sales_max', 'taxpayer_type'])
            ->map(fn ($c) => [
                'id' => (int) $c->id, 'name' => $c->name, 'min' => (float) $c->sales_min,
                'max' => $c->sales_max !== null ? (float) $c->sales_max : null, 'taxpayer_type' => $c->taxpayer_type,
            ])->values();
    }

    /** the bracket the sales fall in */
    private function ccFit($brackets, float $sales): ?array
    {
        return $brackets->first(fn ($b) => $sales >= $b['min'] && ($b['max'] === null || $sales < $b['max']));
    }

    /** yearly gross sales per client_num (one query) */
    private function ccSales(string $year, ?string $clientNum = null): array
    {
        $posted = Schema::hasColumn('t_sales_invoice_detail', 'trans_type') ? "AND S.trans_type = 'posted'" : '';
        $one = $clientNum !== null ? 'AND B.client_num = ?' : '';
        $rows = DB::select("
            SELECT B.client_num, ROUND(COALESCE(SUM(S.net_of_vat + S.vat_exempt + S.zero_rated), 0), 2) AS sales
            FROM t_sales_invoice_detail S
            INNER JOIN m_user_client U ON U.id = S.added_by
            INNER JOIN m_client_account B ON B.id = U.caid
            WHERE S.declared_month BETWEEN ? AND ? AND S.invoice_status_id <> " . self::CC_VOID . " AND S.amount != 0 {$posted} {$one}
            GROUP BY B.client_num",
            array_merge(["{$year}-01", "{$year}-12"], $clientNum !== null ? [$clientNum] : []));
        return collect($rows)->mapWithKeys(fn ($r) => [$r->client_num => (float) $r->sales])->all();
    }

    private function ccResult($brackets, ?int $classId, float $sales, string $year): array
    {
        $cur = $brackets->firstWhere('id', $classId);
        $fit = $this->ccFit($brackets, $sales);
        $exceeds = $cur && $cur['max'] !== null && $sales >= $cur['max'];
        return [
            'year'      => $year,
            'sales'     => $sales,
            'current'   => $cur,
            'suggested' => $fit,
            'missing'   => !$classId,                 // no classification yet
            'exceeds'   => $exceeds,
            // brackets they may move to: the one their sales fit or higher
            'choices'   => $brackets->filter(fn ($b) => $b['max'] === null || $sales < $b['max'])->values(),
        ];
    }

    /**
     * the client's classification: Settings → Classification & Compliance saves m_client.msme_class (nano / micro / …);
     * that one wins (matched to m_classification by name) · else the old classification_id
     */
    private function ccClassId($brackets, ?object $client): ?int
    {
        if (!$client) return null;
        $msme = strtolower(trim((string) ($client->msme_class ?? '')));
        if ($msme !== '') {
            $hit = $brackets->first(fn ($b) => str_starts_with(strtolower(trim((string) $b['name'])), $msme));
            if ($hit) return $hit['id'];
        }
        return $client->classification_id ? (int) $client->classification_id : null;
    }

    private function ccClientCols(): array
    {
        return Schema::hasColumn('m_client', 'msme_class') ? ['client_num', 'classification_id', 'msme_class'] : ['client_num', 'classification_id'];
    }

    /** client_num of the signed-in client (or the client a staff has selected) */
    private function ccClientNum(Request $request): ?string
    {
        $uid = $this->addedByFor($request);
        if (!$uid) return null;
        return DB::table('m_user_client as U')->join('m_client_account as B', 'B.id', '=', 'U.caid')
            ->where('U.id', $uid)->value('B.client_num');
    }

    /* GET /classification-check → { year, sales, current, suggested, exceeds, missing, choices, force } */
    public function ccMine(Request $request)
    {
        $num = $this->ccClientNum($request);
        if (!$num) return response()->json(['exceeds' => false, 'missing' => false]);
        $year = now('Asia/Manila')->format('Y');
        $brackets = $this->ccBrackets();
        $classId = $this->ccClassId($brackets, DB::table('m_client')->where('client_num', $num)->first($this->ccClientCols()));
        $sales = $this->ccSales($year, $num)[$num] ?? 0.0;

        return response()->json($this->ccResult($brackets, $classId, $sales, $year) + [
            'client_num' => $num,
            'force'      => $request->user() instanceof UserClient,   // the owner must update · staff only see the warning
        ]);
    }

    /* POST /classification-check { classification_id } → only a bracket their sales fit or higher */
    public function ccUpdate(Request $request)
    {
        $d = $request->validate(['classification_id' => ['required', 'integer', 'min:1']]);
        $num = $this->ccClientNum($request);
        abort_unless($num, 422, 'No client selected.');
        $year = now('Asia/Manila')->format('Y');
        $sales = $this->ccSales($year, $num)[$num] ?? 0.0;
        $pick = $this->ccBrackets()->firstWhere('id', (int) $d['classification_id']);
        abort_unless($pick, 422, 'Classification not found.');
        abort_if($pick['max'] !== null && $sales >= $pick['max'], 422,
            "Your {$year} sales (₱" . number_format($sales, 2) . ") are already above {$pick['name']}. Pick a higher classification.");

        $upd = ['classification_id' => $pick['id'], 'updated_at' => now()];
        // keep Settings → Classification in step (nano / micro / small / medium / large)
        if (Schema::hasColumn('m_client', 'msme_class') && preg_match('/^(nano|micro|small|medium|large)/i', trim((string) $pick['name']), $m)) {
            $upd['msme_class'] = strtolower($m[1]);
        }
        DB::table('m_client')->where('client_num', $num)->update($upd);
        return response()->json(['ok' => true, 'message' => "Classification updated to {$pick['name']}."]);
    }

    /* GET /my-compliance → { forms: ["0619E", "1601C", …] }  the client's Compliance (Settings → Classification & Compliance) */
    public function ccCompliance(Request $request)
    {
        $num = $this->ccClientNum($request);
        if (!$num || !Schema::hasColumn('m_client', 'compliance_ids')) return response()->json(['forms' => []]);
        $ids = collect(DB::table('m_client')->where('client_num', $num)->pluck('compliance_ids'))
            ->flatMap(fn ($v) => preg_split('/[^0-9]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY))->map(fn ($x) => (int) $x)->unique()->values()->all();
        $table = collect(['m_compliance', 'm_compliances'])->first(fn ($t) => Schema::hasTable($t));
        if (!$ids || !$table) return response()->json(['forms' => []]);
        $col = collect(['compliance', 'name', 'description'])->first(fn ($c) => Schema::hasColumn($table, $c));
        $forms = DB::table($table)->whereIn('id', $ids)->pluck($col)
            ->map(fn ($c) => strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $c)))->filter()->unique()->values();
        return response()->json(['forms' => $forms]);
    }

    /* GET /classification-check/all → { client_num: { sales, current, suggested, exceeds } } for the staff Clients page */
    public function ccAll(Request $request)
    {
        $year = now('Asia/Manila')->format('Y');
        $brackets = $this->ccBrackets();
        $sales = $this->ccSales($year);
        $out = [];
        foreach (DB::table('m_client')->get($this->ccClientCols()) as $c) {
            $r = $this->ccResult($brackets, $this->ccClassId($brackets, $c), $sales[$c->client_num] ?? 0.0, $year);
            if ($r['exceeds'] || $r['missing']) {
                $out[$c->client_num] = ['sales' => $r['sales'], 'current' => $r['current']['name'] ?? null,
                    'suggested' => $r['suggested']['name'] ?? null, 'exceeds' => $r['exceeds'], 'missing' => $r['missing']];
            }
        }
        return response()->json(['year' => $year, 'clients' => (object) $out]);
    }
}