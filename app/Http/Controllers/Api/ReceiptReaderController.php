<?php

namespace App\Http\Controllers\Api;

use App\Models\VendorCustomer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Own receipt reader (no outside AI): Laravel → the IGB Receipt Reader service on your own server.
 *
 *   POST /api/receipt-reader/read file → fields + items + checks, matched to YOUR vendors / products / accounts
 *   POST /api/receipt-reader/learn the saved answer → remembered per vendor (next receipt of that vendor is filled in for you)
 *   GET  /api/receipt-reader/health → is the service running
 *
 * .env:  RECEIPT_READER_URL=http://127.0.0.1:8090 RECEIPT_READER_KEY=<same as READER_KEY of the service>
*/
class ReceiptReaderController extends SalesController
{
    private const MEMORY = 'm_receipt_reader_memory'; // vendor + item text → product / account (learned)
    private const FEEDBACK = 't_receipt_reader_feedback'; // what was read vs what was saved (to measure & train later)
    private const AP = 't_purchase_expense_master';

    private function reader()
    {
        // config/services.php 'receipt_reader' when it has it, otherwise straight from .env
        $c = (array) config('services.receipt_reader', []);
        $url = rtrim((string) (($c['url'] ?? null) ?: env('RECEIPT_READER_URL', 'http://127.0.0.1:8090')), '/');
        $key = (string) (($c['key'] ?? null) ?: env('RECEIPT_READER_KEY', ''));
        $timeout = (int) (($c['timeout'] ?? null) ?: env('RECEIPT_READER_TIMEOUT', 90));
        return [Http::timeout($timeout)->withHeaders(['X-Reader-Key' => $key]), $url];
    }

    /** GET /api/receipt-reader/health */
    public function health()
    {
        [$http, $url] = $this->reader();
        try {
            $r = $http->get("{$url}/health");
            return response()->json(['ok' => $r->ok(), 'engine' => $r->json('engine')], $r->ok() ? 200 : 503);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'The receipt reader is not running.'], 503);
        }
    }

    /**
     * POST /api/receipt-reader/read   multipart: file (jpg/png/webp/pdf, max 12 MB), for = purchase (default) | sales
     *   purchase → the receipt's seller is your VENDOR · sales → the receipt's buyer ("Sold to") is your CUSTOMER
     */
    public function read(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:12288', 'mimes:jpg,jpeg,png,webp,bmp,tif,tiff,pdf'], 'for' => ['nullable', 'in:purchase,sales']]);
        $forSales = $request->input('for') === 'sales';
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);

        [$http, $url] = $this->reader();
        $file = $request->file('file');
        try {
            $r = $http->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())->post("{$url}/read");
        } catch (\Throwable $e) {
            Log::warning('Receipt reader: ' . $e->getMessage());
            return response()->json(['message' => 'The receipt reader is not running. Ask IT to start it.'], 503);
        }
        if (!$r->ok()) return response()->json(['message' => $r->json('detail') ?: 'Couldn\'t read this receipt.'], $r->status() === 401 ? 500 : 422);

        $out = $r->json();
        $f = $out['fields'] ?? [];
        $val = fn ($k) => $f[$k]['value'] ?? null;

        // ---- Document Type: the title printed on the receipt ("SERVICE INVOICE") → m_document_type ----
        $out['document_type'] = $this->documentType($out['lines'] ?? []);

        // ---- sales receipt: the buyer is your customer · default sales item (VARIOUS SALES VAT / SALES VAT) ----
        if ($forSales) {
            $out['customer'] = $this->matchParty($addedBy, 'Customer', $val('buyer_tin'), $val('buyer_name'));
            $out['default_item_id'] = DB::table('m_items')->where('added_by', $addedBy)
                ->where(fn ($q) => $q->whereRaw("UPPER(TRIM(description)) REGEXP '^VARIOUS SALES[[:space:]-]*(VAT|VT|VATABLE|VATABLES)$'")
                    ->orWhereRaw("UPPER(TRIM(description)) REGEXP '^SALES[[:space:]-]*(VAT|VT|VATABLE|VATABLES)$'"))
                ->value('id');
            unset($out['merged_lines']);
            return response()->json($out);
        }

        // ---- vendor: by TIN (first 9 digits), else by name ----
        $vendor = $this->matchVendor($addedBy, $val('vendor_tin'), $val('vendor_name'));
        $out['vendor'] = $vendor;

        // ---- same receipt saved already? (vendor + document no., not void) ----
        $out['duplicates'] = $this->duplicates($addedBy, $vendor['id'] ?? null, $val('doc_no'), $val('total'), $val('date'));
        if ($out['duplicates']) $out['needs_review'] = true;

        // ---- what this vendor's receipts were booked to before ----
        $key = $this->vendorKey($val('vendor_tin'), $val('vendor_name'));
        $mem = $this->memory($addedBy, $key);
        $out['default_account_code'] = $mem['default_account'] ?? null;
        $out['items'] = array_map(function ($it) use ($mem) {
            $hit = $mem['items'][$this->textKey($it['description'] ?? '')] ?? null;
            return $it + ['item_id' => $hit->item_id ?? null, 'account_code' => $hit->account_code ?? ($mem['default_account'] ?? null), 'learned' => (bool) $hit];
        }, $out['items'] ?? []);

        unset($out['merged_lines']);
        return response()->json($out);
    }

    /**
     * POST /api/receipt-reader/learn  (after the scan is saved)
     * { vendor_id?, vendor_tin?, vendor_name?, account_code?, lines: [{ description, item_id?, account_code? }], read?: {…reader output}, saved?: {…what was saved} }
     */
    public function learn(Request $request)
    {
        $d = $request->validate([
            'vendor_id' => ['nullable', 'integer'], 'vendor_tin' => ['nullable', 'string', 'max:30'], 'vendor_name' => ['nullable', 'string', 'max:255'],
            'account_code' => ['nullable', 'string', 'max:30'],
            'lines' => ['array'], 'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.item_id' => ['nullable', 'integer'], 'lines.*.account_code' => ['nullable', 'string', 'max:30'],
            'read' => ['nullable', 'array'], 'saved' => ['nullable', 'array'], 'reference_no' => ['nullable', 'string', 'max:60'],
        ]);
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);
        if (!Schema::hasTable(self::MEMORY)) return response()->json(['message' => 'Run the migration first.'], 500);

        $tin = $d['vendor_tin'] ?? null;
        $name = $d['vendor_name'] ?? null;
        if (!empty($d['vendor_id']) && (!$tin || !$name)) {
            $v = VendorCustomer::where('id', $d['vendor_id'])->first(['name', 'tin']);
            $tin = $tin ?: ($v->tin ?? null);
            $name = $name ?: ($v->name ?? null);
        }
        $key = $this->vendorKey($tin, $name);
        if (!$key) return response()->json(['message' => 'Nothing to learn (no vendor).'], 422);

        $now = now();
        $rows = [['', null, $d['account_code'] ?? null]];   // '' = the vendor's usual account
        foreach ($d['lines'] ?? [] as $l) $rows[] = [$this->textKey($l['description']), $l['item_id'] ?? null, $l['account_code'] ?? null];

        DB::transaction(function () use ($rows, $addedBy, $key, $d, $now) {
            foreach ($rows as [$text, $itemId, $acct]) {
                if (!$itemId && !$acct) continue;
                $where = ['added_by' => $addedBy, 'vendor_key' => $key, 'text_key' => $text];
                $old = DB::table(self::MEMORY)->where($where)->first();
                $row = ['vendor_id' => $d['vendor_id'] ?? null, 'item_id' => $itemId, 'account_code' => $acct, 'updated_at' => $now];
                if ($old) DB::table(self::MEMORY)->where('id', $old->id)->update($row + ['hits' => $old->hits + 1]);
                else DB::table(self::MEMORY)->insert($where + $row + ['hits' => 1, 'created_at' => $now]);
            }
            if (Schema::hasTable(self::FEEDBACK) && (!empty($d['read']) || !empty($d['saved']))) {
                DB::table(self::FEEDBACK)->insert([
                    'added_by' => $addedBy, 'vendor_key' => $key, 'reference_no' => $d['reference_no'] ?? null,
                    'read_json' => json_encode($d['read'] ?? null), 'saved_json' => json_encode($d['saved'] ?? null),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        return response()->json(['message' => 'Learned.']);
    }

    /* ---------------- helpers ---------------- */

    /** letters / digits only, upper case: "Service  Invoice:" → "SERVICE INVOICE" */
    private function plain(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 ]+/', ' ', mb_strtoupper($s))));
    }

    /**
     * the receipt title → m_document_type { id, name }, null when none matches.
     * Looks at the top 60% of the receipt; the longest name that appears wins ("CASH SALES INVOICE" over "SALES INVOICE",
     * "SERVICE INVOICE" over "INVOICE"). Short names (POS, SOA, 2307 …) only when they are the whole line.
     * A slightly misread title (SERVlCE lNVOICE) still matches when ≥ 85 % the same.
     */
    private function documentType(array $lines): ?array
    {
        if (!$lines || !Schema::hasTable('m_document_type')) return null;
        $types = DB::table('m_document_type')->get(['id', 'name'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'name' => $t->name, 'key' => $this->plain((string) $t->name)])
            ->filter(fn ($t) => $t['key'] !== '')->values();
        if ($types->isEmpty()) return null;

        $top = array_slice($lines, 0, max(8, (int) ceil(count($lines) * 0.6)));
        $best = null;
        foreach ($top as $i => $l) {
            // OCR mix-ups inside words: 0→O, 1/l/|→I
            $line = $this->plain(strtr((string) ($l['text'] ?? ''), ['0' => 'O', '|' => 'I']));
            $lineI = str_replace('L', 'I', $line);
            if ($line === '') continue;
            foreach ($types as $t) {
                $k = $t['key'];
                $short = mb_strlen($k) < 5;
                $score = 0;
                if ($short) {
                    if ($line === $k) $score = 50;
                } elseif (preg_match('/(^| )' . preg_quote($k, '/') . '( |$)/', $line)) {
                    $score = 100 + mb_strlen($k);
                } else {
                    // misread title: compare the line (or the same-length part of it) with the name
                    $kI = str_replace('L', 'I', $k);
                    $len = mb_strlen($kI);
                    if (abs(mb_strlen($lineI) - $len) <= max(3, (int) ($len * 0.3)) && $len <= 255 && mb_strlen($lineI) <= 255) {
                        $ratio = 1 - levenshtein($lineI, $kI) / max($len, mb_strlen($lineI));
                        if ($ratio >= 0.85) $score = 60 + mb_strlen($k);
                    }
                }
                // a title printed on 2 lines ("Sales" / "INVOICE" in a box at the right edge, next to other text):
                // the end of this line + the end of the next one, or the start of both, or this line alone + anywhere in the next
                if (!$score && !$short && str_contains($k, ' ') && isset($top[$i + 1])) {
                    $next = $this->plain(strtr((string) ($top[$i + 1]['text'] ?? ''), ['0' => 'O', '|' => 'I']));
                    $w = explode(' ', $k);
                    for ($cut = 1; $cut < count($w) && !$score; $cut++) {
                        $a = implode(' ', array_slice($w, 0, $cut));
                        $b = implode(' ', array_slice($w, $cut));
                        $ends = fn ($s, $x) => $s === $x || str_ends_with($s, ' ' . $x);
                        $starts = fn ($s, $x) => $s === $x || str_starts_with($s, $x . ' ');
                        if (($ends($line, $a) && $ends($next, $b)) || ($starts($line, $a) && $starts($next, $b))
                            || ($line === $a && preg_match('/(^| )' . preg_quote($b, '/') . '( |$)/', $next))) {
                            $score = 90 + mb_strlen($k);
                        }
                    }
                }
                // the title is usually near the top: a small bonus for earlier lines
                if ($score && (!$best || $score - $i * 0.1 > $best['score'])) {
                    $best = ['id' => $t['id'], 'name' => $t['name'], 'score' => $score - $i * 0.1, 'line' => $i];
                }
            }
        }
        return $best ? ['id' => $best['id'], 'name' => $best['name'], 'line' => $best['line']] : null;
    }

    private function tinDigits(?string $tin): string
    {
        return substr(preg_replace('/\D/', '', (string) $tin), 0, 9);
    }

    private function vendorKey(?string $tin, ?string $name): ?string
    {
        $t = $this->tinDigits($tin);
        if (strlen($t) === 9) return "tin:{$t}";
        $n = $this->textKey((string) $name);
        return $n !== '' ? "name:{$n}" : null;
    }

    /** "Alaska Evap 370ml." → "ALASKA EVAP 370ML" (same item, however the receipt spaces / punctuates it) */
    private function textKey(string $s): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9 ]+/', ' ', mb_strtoupper($s)))), 0, 120);
    }

    private function matchVendor(int $addedBy, ?string $tin, ?string $name): array
    {
        return $this->matchParty($addedBy, 'Vendor', $tin, $name);
    }

    /** your Vendor / Customer: by TIN (first 9 digits), else by name */
    private function matchParty(int $addedBy, string $type, ?string $tin, ?string $name): array
    {
        $q = VendorCustomer::where('user_type', $type)->where('entry_by', $addedBy);
        $t = $this->tinDigits($tin);
        if (strlen($t) === 9) {
            $hits = (clone $q)->whereRaw("REPLACE(REPLACE(tin, '-', ''), ' ', '') LIKE ?", [$t . '%'])->limit(5)->get(['id', 'name', 'tin']);
            if ($hits->count() === 1) return ['id' => $hits->first()->id, 'name' => $hits->first()->name, 'by' => 'tin', 'candidates' => $hits];
            if ($hits->count() > 1) return ['id' => null, 'by' => 'tin', 'candidates' => $hits];
        }
        $n = trim((string) $name);
        if (mb_strlen($n) >= 3) {
            $hits = (clone $q)->where('name', 'like', '%' . $n . '%')->limit(5)->get(['id', 'name', 'tin']);
            if ($hits->count() === 1) return ['id' => $hits->first()->id, 'name' => $hits->first()->name, 'by' => 'name', 'candidates' => $hits];
            if ($hits->count()) return ['id' => null, 'by' => 'name', 'candidates' => $hits];
        }
        return ['id' => null, 'by' => null, 'candidates' => [], 'new' => ['name' => $name, 'tin' => $tin]];
    }

    private function duplicates(int $addedBy, ?int $vendorId, ?string $docNo, $total, ?string $date): array
    {
        if (!Schema::hasTable(self::AP)) return [];
        $q = DB::table(self::AP)->where('added_by', $addedBy)->where(fn ($w) => $w->whereNull('invoice_status_id')->orWhere('invoice_status_id', '<>', 5));
        if ($vendorId && $docNo) {
            $q->where('vendor_id', $vendorId)->where('document_no', $docNo);
        } elseif ($vendorId && $total && $date) {
            $q->where('vendor_id', $vendorId)->whereDate('transaction_date', $date)->whereBetween('grand_total', [(float) $total - 0.01, (float) $total + 0.01]);
        } else {
            return [];
        }
        return $q->limit(5)->get(['id', 'invoice_no', 'document_no', 'transaction_date', 'grand_total'])->all();
    }

    private function memory(int $addedBy, ?string $key): array
    {
        if (!$key || !Schema::hasTable(self::MEMORY)) return ['items' => []];
        $rows = DB::table(self::MEMORY)->where('added_by', $addedBy)->where('vendor_key', $key)->get();
        $def = $rows->firstWhere('text_key', '');
        return [
            'default_account' => $def->account_code ?? null,
            'items' => $rows->where('text_key', '<>', '')->keyBy('text_key')->all(),
        ];
    }
}