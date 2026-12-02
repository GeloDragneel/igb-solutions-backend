<?php

namespace App\Http\Controllers\Api;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Attachment (many files: images, PDF, Word, Excel) for Sales / Purchases / Expenses / Purchase Orders  (t_transaction_images)
 *   GET    /api/trans-images/{module}/{id}             tiIndex   list
 *   POST   /api/trans-images/{module}/{id}             tiStore   upload (multipart: images[])
 *   GET    /api/trans-images/{module}/{id}/{imageId}   tiShow    the file
 *   DELETE /api/trans-images/{module}/{id}/{imageId}   tiDestroy
 */
class TransactionImageController extends SalesController
{
    const TI_TABLE = 't_transaction_images';
    const TI_MAX = 30;

    /** module → master table (the record must belong to the client) */
    private const TI_MODULES = [
        'sales'           => 't_sales_invoice_master',
        'purchases'       => 't_purchase_expense_master',
        'expenses'        => 't_purchase_expense_master',
        'purchase-orders' => 't_porder_master',
    ];

    /** same S3 folders as the existing attachments (SalesController / ApInvoiceController / PurchaseOrderController) */
    private const TI_FOLDERS = [
        'sales'           => 'Sales_Invoices',
        'purchases'       => 'Vendor_Invoices',
        'expenses'        => 'Expenses_Transaction',
        'purchase-orders' => 'Vendor_Puchase_Order',
    ];

    private function tiOwner(Request $request, string $module, int $id): ?int
    {
        return $this->tiMaster($request, $module, $id)?->added_by;
    }

    private function tiMaster(Request $request, string $module, int $id): ?object
    {
        $table = self::TI_MODULES[$module] ?? null;
        $by = $this->addedByFor($request);
        if (!$table || !$by) return null;
        return DB::table($table)->where('id', $id)->where('added_by', $by)->first();
    }

    public function tiIndex(Request $request, string $module, int $id)
    {
        $m = $this->tiMaster($request, $module, $id);
        if (!$m) return response()->json(['message' => 'Record not found.'], 404);
        return response()->json(DB::table(self::TI_TABLE)->where('module', $module)->where('trans_id', $id)->where('added_by', $m->added_by)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'file_name', 'size', 'created_at']));
    }

    public function tiStore(Request $request, string $module, int $id)
    {
        $by = $this->tiOwner($request, $module, $id);
        if (!$by) return response()->json(['message' => 'Record not found.'], 404);

        $request->validate(
            ['images' => ['required', 'array', 'max:' . self::TI_MAX], 'images.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,gif,webp,bmp,pdf,doc,docx,xls,xlsx']],
            ['images.*.mimes' => 'Only images, PDF, Word or Excel files.', 'images.*.max' => 'Each file must be 10 MB or less.']
        );

        $q = DB::table(self::TI_TABLE)->where('module', $module)->where('trans_id', $id)->where('added_by', $by);
        $have = (clone $q)->count();
        if ($have + count($request->file('images')) > self::TI_MAX) {
            return response()->json(['message' => 'Up to ' . self::TI_MAX . ' files only.'], 422);
        }
        $pos = (int) (clone $q)->max('sort_order');

        $saved = 0;
        $failed = 0;
        foreach ($request->file('images') as $file) {
            try {
                // same key as the old upload: {folder}/{record id}-{clean name}; a name already used gets -2, -3 …
                $disk  = Storage::disk('s3');
                $clean = preg_replace('/[^A-Za-z0-9_\.-]/', '_', $file->getClientOriginalName());
                $base  = pathinfo($clean, PATHINFO_FILENAME);
                $ext   = pathinfo($clean, PATHINFO_EXTENSION);
                $name  = $clean;
                for ($n = 2; $disk->exists(self::TI_FOLDERS[$module] . "/{$id}-{$name}"); $n++) {
                    $name = $base . "-{$n}" . ($ext !== '' ? ".{$ext}" : '');
                }
                $key = $disk->putFileAs(self::TI_FOLDERS[$module], $file, "{$id}-{$name}");
                if (!$key) throw new \RuntimeException('upload failed');
                DB::table(self::TI_TABLE)->insert([
                    'module' => $module, 'trans_id' => $id, 'added_by' => $by, 'path' => $key,
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'size' => (int) $file->getSize(),
                    'sort_order' => ++$pos, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $saved++;
            } catch (\Throwable $e) {
                report($e);
                $failed++;
            }
        }

        if (!$saved) return response()->json(['message' => 'Upload failed. Please try again.'], 422);
        return response()->json(['message' => $failed ? "{$saved} uploaded, {$failed} failed." : "{$saved} file" . ($saved === 1 ? '' : 's') . ' uploaded.']);
    }

    public function tiShow(Request $request, string $module, int $id, int $imageId)
    {
        $by = $this->tiOwner($request, $module, $id);
        if (!$by) return response()->json(['message' => 'Record not found.'], 404);
        $path = DB::table(self::TI_TABLE)->where('id', $imageId)->where('module', $module)->where('trans_id', $id)->where('added_by', $by)->value('path');
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('s3');
        if (!$path || !$disk->exists($path)) return response()->json(['message' => 'File not found.'], 404);
        $name = DB::table(self::TI_TABLE)->where('id', $imageId)->value('file_name') ?: basename($path);
        return $disk->response($path, $name);
    }

    public function tiDestroy(Request $request, string $module, int $id, int $imageId)
    {
        $m = $this->tiMaster($request, $module, $id);
        if (!$m) return response()->json(['message' => 'Record not found.'], 404);
        $by = $m->added_by;

        $row = DB::table(self::TI_TABLE)->where('id', $imageId)->where('module', $module)->where('trans_id', $id)->where('added_by', $by)->first();
        if (!$row) return response()->json(['message' => 'File not found.'], 404);
        try { Storage::disk('s3')->delete($row->path); } catch (\Throwable $e) { report($e); }
        DB::table(self::TI_TABLE)->where('id', $row->id)->delete();
        return response()->json(['message' => 'File removed.']);
    }
}