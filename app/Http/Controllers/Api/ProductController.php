<?php

namespace App\Http\Controllers\Api;

use App\Models\BegBalanceProduct;
use App\Models\ItemClass;
use App\Models\Items;
use App\Models\PriceHistory;
use App\Models\ProductUnit;
use App\Models\SalesInvoiceDetail;
use App\Models\TaxType;
use App\Models\UnitType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Filesystem\FilesystemAdapter;
class ProductController extends SalesController
{
    /* ---------- list ---------- */

    /* GET /api/products */
    public function listProducts(Request $request)
    {
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json([]);

        $classes = ItemClass::pluck('name', 'id');
        $taxes   = TaxType::pluck('name', 'id');

        $rows = Items::where('added_by', $addedBy)->orderBy('item_code')->get();

        return response()->json($rows->map(fn ($i) => [
            'id'                       => $i->id,
            'item_code'                => $i->item_code,
            'description'              => $i->description,
            'upc_sku'                  => $i->upc_sku,
            'item_class_id'            => $i->item_class_id,
            'item_class'               => $classes[$i->item_class_id] ?? null,
            'tax_type_id'              => $i->tax_type_id,
            'tax_type'                 => $taxes[$i->tax_type_id] ?? null,
            'price'                    => (float) $i->price,
            'last_unit_cost'           => (float) $i->last_unit_cost,
            'equivalent_conversion'    => $i->equivalent_conversion,
            'gl_sales_account'         => $i->gl_sales_account,
            'gl_inventory_account'     => $i->gl_inventory_account,
            'gl_cost_of_sales_account' => $i->gl_cost_of_sales_account,
            'input_vat_account'        => $i->input_vat_account,
            'output_vat_account'       => $i->output_vat_account,
            'minimum_stock'            => $i->minimum_stock,
            'reorder_quantity'         => $i->reorder_quantity,
            'life_type'                => $i->life_type ?: 'infinite',
            'life_date'                => $i->life_date ? substr((string) $i->life_date, 0, 10) : null,
            'life_value'               => $i->life_value,
            'life_unit'                => $i->life_unit,
            'serial_label'             => $i->serial_label,
            'sold_by_qty'              => (int) ($i->sold_by_qty ?? 1) === 1,
            'sold_by_amount'           => (int) ($i->sold_by_amount ?? 0) === 1,
            'warranty_value'           => $i->warranty_value,
            'warranty_unit'            => $i->warranty_unit,
            'service_rate'             => $i->service_rate,
            'service_duration_value'   => $i->service_duration_value !== null ? (float) $i->service_duration_value : null,
            'service_duration_unit'    => $i->service_duration_unit,
        ])->values());
    }

    /* GET /api/products-lookups  (dropdowns) */
    public function productLookups(Request $request)
    {
        return response()->json([
            'item_classes' => ItemClass::orderBy('name')->get(['id', 'name']),
            'tax_types'    => TaxType::orderBy('name')->get(['id', 'name']),
            'unit_types'   => $this->unitTypesFor((int) $this->addedByFor($request))->get(['id', 'name']),
        ]);
    }

    /* ---------- unit types per client (m_unit_type.client_id; NULL = shared by every client) ---------- */

    private function unitTypeTable(): string
    {
        return (new UnitType)->getTable();
    }

    private function unitTypesFor(int $addedBy)
    {
        $t = $this->unitTypeTable();
        $q = DB::connection((new UnitType)->getConnectionName())->table($t)->orderBy('name');
        if (Schema::connection((new UnitType)->getConnectionName())->hasColumn($t, 'client_id')) {
            $q->where(fn ($w) => $w->whereNull('client_id')->orWhere('client_id', $addedBy));
        }
        return $q;
    }

    /* POST /api/unit-types  { name } → { id, name }  (already there – shared or this client's – → that one) */
    public function storeUnitType(Request $request)
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:50']], ['name.required' => 'Enter the unit name.']);
        $addedBy = (int) $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);
        $name = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $d['name'])));

        $hit = (clone $this->unitTypesFor($addedBy))->whereRaw('UPPER(TRIM(name)) = ?', [$name])->first(['id', 'name']);
        if ($hit) return response()->json(['id' => (int) $hit->id, 'name' => $hit->name, 'message' => "{$hit->name} is already in the list."]);

        $conn = (new UnitType)->getConnectionName();
        $t = $this->unitTypeTable();
        $cols = array_flip(Schema::connection($conn)->getColumnListing($t));
        $id = DB::connection($conn)->table($t)->insertGetId(array_intersect_key([
            'name' => $name, 'client_id' => $addedBy, 'created_at' => now(), 'updated_at' => now(),
        ], $cols));
        return response()->json(['id' => (int) $id, 'name' => $name, 'message' => "Unit {$name} added."]);
    }

    /* POST /api/products/quick  { description } → the new product (typed in a search that found nothing)
       Stock Item · VAT · next Item ID · its own accounts "Sales / Inventory / Cost of Sales - NAME" next to the other products' ones */
    public function quickProduct(Request $request)
    {
        $d = $request->validate(['description' => ['required', 'string', 'max:255']], ['description.required' => 'Enter the item name.']);
        $addedBy = (int) $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);
        $name = trim(preg_replace('/\s+/', ' ', $d['description']));

        $hit = Items::where('added_by', $addedBy)->whereRaw('UPPER(TRIM(description)) = ?', [mb_strtoupper($name)])->first();
        if ($hit) return response()->json($this->quickRow($hit) + ['message' => "{$hit->item_code} {$hit->description} is already in your products."]);

        $item = (new Items)->getConnection()->transaction(function () use ($addedBy, $name) {
            $conn = (new Items)->getConnectionName();
            $itemCols = array_flip(Schema::connection($conn)->getColumnListing('m_items'));
            $classId = ItemClass::whereRaw("LOWER(TRIM(name)) = 'stock item'")->value('id') ?: 1;
            $vatId = TaxType::get(['id', 'name'])->first(fn ($t) => preg_match('/^\s*vat(able)?\s*$/i', (string) $t->name))?->id;

            $item = new Items();
            $item->forceFill(array_intersect_key([
                'item_code' => $this->nextItemCode($addedBy), 'description' => $name, 'item_class_id' => $classId, 'tax_type_id' => $vatId,
                'gl_sales_account' => $this->quickAccount($addedBy, 'Sales', $name),
                'gl_inventory_account' => $this->quickAccount($addedBy, 'Inventory', $name),
                'gl_cost_of_sales_account' => $this->quickAccount($addedBy, 'Cost of Sales', $name),
                'input_vat_account' => $this->sharedAccount($addedBy, 'input_vat_account'),
                'output_vat_account' => $this->sharedAccount($addedBy, 'output_vat_account'),
                'price' => 0, 'last_unit_cost' => 0, 'minimum_stock' => 0, 'reorder_quantity' => 0, 'life_type' => 'infinite',
                'sold_by_qty' => 1, 'sold_by_amount' => 0, 'is_active' => 1, 'added_by' => $addedBy,
            ], $itemCols))->save();
            return $item;
        });
        return response()->json($this->quickRow($item) + ['message' => "{$item->item_code} {$item->description} added to your products."]);
    }

    private function quickRow(Items $i): array
    {
        return ['id' => (int) $i->id, 'item_code' => $i->item_code, 'description' => $i->description,
            'item_class_id' => $i->item_class_id, 'last_unit_cost' => (float) $i->last_unit_cost, 'price' => (float) $i->price];
    }

    /** next Item ID: the highest number + 1, same length ("007" → "008"); none yet → "001" */
    private function nextItemCode(int $addedBy): string
    {
        $codes = Items::where('added_by', $addedBy)->pluck('item_code')->filter(fn ($c) => preg_match('/^\d+$/', (string) $c));
        $max = $codes->max(fn ($c) => (int) $c) ?? 0;
        $len = max(3, (int) $codes->max(fn ($c) => strlen((string) $c)));
        do {
            $code = str_pad((string) ++$max, $len, '0', STR_PAD_LEFT);
        } while (Items::where('added_by', $addedBy)->where('item_code', $code)->exists());
        return $code;
    }

    /** the account the other products use most for this column (Input / Output VAT are shared) */
    private function sharedAccount(int $addedBy, string $col): ?string
    {
        return Items::where('added_by', $addedBy)->whereNotNull($col)->where($col, '<>', '')
            ->groupBy($col)->orderByRaw('COUNT(*) DESC')->value($col);
    }

    /** "Prefix - NAME": the existing one, else a new account under the same header as the other "Prefix - …" accounts
     *  (copied from one of them, next free code); no such account yet → the products' most used one */
    private function quickAccount(int $addedBy, string $prefix, string $name): ?string
    {
        if (!Schema::hasTable('m_charts_of_account')) return null;
        $coa = DB::table('m_charts_of_account')->where('added_by', $addedBy);
        $want = $this->coaNorm("{$prefix} - {$name}");
        $all = (clone $coa)->get();
        if ($own = $all->first(fn ($a) => $this->coaNorm((string) $a->account_name) === $want)) return (string) $own->account_code;

        $sib = $all->filter(fn ($a) => preg_match('/^' . preg_quote($prefix, '/') . '\s*-\s*/i', (string) $a->account_name)
            && (string) ($a->root_name ?? '') !== '' && (string) $a->root_name !== '0')->sortByDesc('account_code')->first();
        if (!$sib) {
            $col = ['Sales' => 'gl_sales_account', 'Inventory' => 'gl_inventory_account', 'Cost of Sales' => 'gl_cost_of_sales_account'][$prefix];
            return $this->sharedAccount($addedBy, $col);
        }
        $codes = $all->pluck('account_code')->map(fn ($c) => (string) $c)->flip();
        $next = (int) $all->where('root_name', $sib->root_name)->max(fn ($a) => (int) $a->account_code) + 1;
        while (isset($codes[(string) $next])) $next++;

        $row = (array) $sib;
        unset($row['id']);
        $row['account_code'] = (string) $next;
        $row['account_name'] = mb_substr("{$prefix} - {$name}", 0, 150);
        foreach (['created_at', 'updated_at'] as $ts) if (array_key_exists($ts, $row)) $row[$ts] = now();
        DB::table('m_charts_of_account')->insert($row);
        return (string) $next;
    }

    private function ownItem(Request $request, int $id): ?Items
    {
        return Items::where('id', $id)->where('added_by', $this->addedByFor($request))->first();
    }

    /* GET /api/products/{id}/units */
    public function productUnits(Request $request, int $id)
    {
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);

        return response()->json(
            ProductUnit::where('product_id', $id)->orderBy('id')
                ->get(['id', 'unit_type_id', 'description', 'price', 'cost'])
        );
    }

    /* GET /api/products/{id}/price-history
       each price change + the cost on the Purchase Orders (t_porder_*) at that time and the profit margin:
         cost      = unit price on the latest PO (not VOID) of this item dated on / before the price change
         margin    = price − cost          margin_pct = margin ÷ price × 100        (no PO yet → null) */
    public function priceHistory(Request $request, int $id)
    {
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);

        $pos = Schema::hasTable('t_porder_detail')
            ? DB::table('t_porder_detail as D')
                ->join('t_porder_master as M', 'M.id', '=', 'D.po_master_id')
                ->where('D.item_id', $id)
                ->where(fn ($q) => $q->whereNull('M.po_status_id')->orWhere('M.po_status_id', '<>', 5))   // 5 = VOID
                ->whereNotNull('M.po_date')
                ->orderBy('M.po_date')->orderBy('D.id')
                ->get(['M.po_date', 'M.po_number', 'D.price'])
                ->map(fn ($p) => ['date' => substr((string) $p->po_date, 0, 10), 'po' => $p->po_number, 'cost' => (float) $p->price])
                ->values()->all()
            : [];

        // latest PO cost on or before a date (POs are sorted by date)
        $costAt = function (?string $date) use ($pos) {
            $hit = null;
            $day = substr((string) $date, 0, 10);
            foreach ($pos as $p) {
                if ($p['date'] > $day) break;
                $hit = $p;
            }
            return $hit;
        };

        return response()->json(
            PriceHistory::where('item_id', $id)->orderByDesc('id')->get(['price', 'created_at'])
                ->map(function ($h) use ($costAt) {
                    $date  = $h->created_at?->format('Y-m-d H:i:s');
                    $price = (float) $h->price;
                    $po    = $costAt($date);
                    $cost  = $po ? round($po['cost'], 4) : null;
                    $margin = $cost !== null ? round($price - $cost, 4) : null;
                    return [
                        'price'      => $price,
                        'date'       => $date,
                        'cost'       => $cost,
                        'po_number'  => $po['po'] ?? null,
                        'po_date'    => $po['date'] ?? null,
                        'margin'     => $margin,
                        'margin_pct' => $margin !== null && $price > 0 ? round($margin / $price * 100, 2) : null,
                    ];
                })
        );
    }

    /* ---------- save ---------- */

    private function productRules(int $addedBy, ?int $id): array
    {
        return [
            'item_code'                => [
                'required', 'string', 'max:50',
                Rule::unique('m_items', 'item_code')->where('added_by', $addedBy)->ignore($id),
            ],
            'description'              => ['required', 'string', 'max:255'],
            'upc_sku'                  => ['nullable', 'string', 'max:100'],
            'item_class_id'            => ['required', 'integer', 'min:1'],
            'tax_type_id'              => ['nullable', 'integer'],
            'equivalent_conversion'    => ['nullable', 'numeric'],
            'gl_sales_account'         => ['nullable', 'string', 'max:20'],
            'gl_inventory_account'     => ['nullable', 'string', 'max:20'],
            'gl_cost_of_sales_account' => ['nullable', 'string', 'max:20'],
            'input_vat_account'        => ['nullable', 'string', 'max:20'],
            'output_vat_account'       => ['nullable', 'string', 'max:20'],
            'minimum_stock'            => ['nullable', 'numeric', 'min:0'],
            'reorder_quantity'         => ['nullable', 'numeric', 'min:0'],
            'units'                    => ['nullable', 'array'],
            'units.*.id'               => ['nullable', 'integer'],
            'units.*.unit_type_id'     => ['required', 'integer', 'min:1'],
            'units.*.value'            => ['nullable', 'numeric'],
            'units.*.price'            => ['nullable', 'numeric', 'min:0'],
            'units.*.cost'             => ['nullable', 'numeric', 'min:0'],
            // item life
            'life_type'                => ['nullable', 'in:infinite,date,duration'],
            'life_date'                => ['nullable', 'required_if:life_type,date', 'date'],
            'life_value'               => ['nullable', 'required_if:life_type,duration', 'integer', 'min:1'],
            'life_unit'                => ['nullable', 'required_if:life_type,duration', 'in:days,weeks,months,years'],
            // images: kept order; existing ids or "new:N" (N = index in images[]) · thumbnail = one of them
            'image_order'              => ['nullable', 'array'],
            'image_order.*'            => ['string', 'max:20'],
            'image_thumb'              => ['nullable', 'string', 'max:20'],
            // per Item Class
            'serial_label'             => ['nullable', 'string', 'max:30'],
            // Sold by: Quantity and/or Fixed amount (₱) – e.g. gas is bought by amount, not by liters
            'sold_by_qty'              => ['nullable', 'boolean'],
            'sold_by_amount'           => ['nullable', 'boolean'],
            'warranty_value'           => ['nullable', 'integer', 'min:0'],
            'warranty_unit'            => ['nullable', 'in:days,months,years'],
            'service_rate'             => ['nullable', 'string', 'max:20'],
            'service_duration_value'   => ['nullable', 'numeric', 'min:0'],
            'service_duration_unit'    => ['nullable', 'in:minutes,hours,days'],
            'variants'                 => ['nullable', 'array', 'max:500'],
            'variants.*.id'            => ['nullable', 'integer'],
            'variants.*.size'          => ['nullable', 'string', 'max:50'],
            'variants.*.color'         => ['nullable', 'string', 'max:50'],
            'variants.*.sku'           => ['nullable', 'string', 'max:100'],
            'variants.*.price'         => ['nullable', 'numeric', 'min:0'],
            'variants.*.is_active'     => ['nullable', 'boolean'],
            'serials'                  => ['nullable', 'array', 'max:10000'],
            'serials.*.id'             => ['nullable', 'integer'],
            'serials.*.serial_no'      => ['required', 'string', 'max:100'],
            'serials.*.status'         => ['nullable', 'in:In stock,Sold,Defective,Returned'],
            'serials.*.remarks'        => ['nullable', 'string', 'max:255'],
            'components'               => ['nullable', 'array', 'max:200'],
            'components.*.id'          => ['nullable', 'integer'],
            'components.*.component_item_id' => ['required', 'integer', 'min:1'],
            'components.*.quantity'    => ['required', 'numeric', 'gt:0'],
            'components.*.unit_type_id' => ['nullable', 'integer'],                     // the component's unit (PC, BOX, LITER …)
            'components.*.unit_qty'    => ['nullable', 'numeric', 'gt:0'],
            'components.*.unit_cost'   => ['nullable', 'numeric', 'min:0'],              // typed Unit Cost (empty = last unit cost × unit size)               // base units in that unit (BOX = 12)
        ];
    }

    private function productMessages(): array
    {
        return [
            'item_code.required'             => 'Item ID is required',
            'item_code.unique'               => 'This Item ID already exists.',
            'description.required'           => 'Description is required',
            'item_class_id.required'         => 'Item Class is required',
            'item_class_id.min'              => 'Item Class is required',
            'units.*.unit_type_id.required'  => 'Choose a unit for every unit row.',
            'units.*.unit_type_id.min'       => 'Choose a unit for every unit row.',
            'life_date.required_if'          => 'Choose the expiration date.',
            'life_value.required_if'         => 'Enter how long the item lasts.',
            'life_value.min'                 => 'Item life must be at least 1.',
            'life_unit.required_if'          => 'Choose days, weeks, months or years.',
            'serials.*.serial_no.required'   => 'A serial number row is empty.',
            'components.*.component_item_id.required' => 'Pick the item on every component row.',
            'components.*.quantity.gt'       => 'Component quantity must be more than 0.',
            'components.*.unit_qty.gt'       => 'Component unit qty must be more than 0.',
        ];
    }

    /* POST /api/products            (multipart: data + image) */
    public function storeProduct(Request $request)
    {
        return $this->saveProduct($request, null);
    }

    /* POST /api/products/{id}       (multipart: data + image) */
    public function updateProduct(Request $request, int $id)
    {
        return $this->saveProduct($request, $id);
    }

    private function saveProduct(Request $request, ?int $id)
    {
        $addedBy = $this->addedByFor($request);
        if (!$addedBy) return response()->json(['message' => 'No client account selected.'], 422);

        $request->validate([
            'data'  => ['required', 'json'],
            'image'    => ['nullable', 'image', 'max:5120'],
            'images'   => ['nullable', 'array', 'max:20'],
            'images.*' => ['image', 'max:5120'],
        ], ['images.*.image' => 'Every file must be an image.', 'images.*.max' => 'Each image must be 5 MB or less.', 'images.max' => 'Up to 20 images only.']);

        $d = Validator::make(
            json_decode($request->input('data'), true) ?? [],
            $this->productRules($addedBy, $id),
            $this->productMessages()
        )->validate();

        $item = $id ? $this->ownItem($request, $id) : new Items();
        if (!$item) return response()->json(['message' => 'Product not found.'], 404);

        $units = collect($d['units'] ?? []);

        // per Item Class: no duplicate serials / variants · components must be your own products (not this one)
        if ($err = $this->pcCheck($d, $addedBy, $id)) return response()->json(['message' => $err], 422);

        // only the m_items columns this database has (a column whose migration didn't run yet would crash the SAVE)
        $conn = (new Items)->getConnectionName();
        $itemCols = array_flip(Schema::connection($conn)->getColumnListing('m_items'));
        $hasTable = fn ($t) => Schema::connection($conn)->hasTable($t);

        // the product's own accounts ("Sales - NAME" …) follow a name change (see coaFollowName)
        $oldName = $item->exists ? (string) $item->description : null;

        (new Items)->getConnection()->transaction(function () use ($item, $d, $units, $addedBy, $itemCols, $hasTable, $oldName) {
            $item->forceFill(array_intersect_key([
                'item_code'                => $d['item_code'],
                'description'              => $d['description'],
                'upc_sku'                  => $d['upc_sku'] ?? null,
                'item_class_id'            => $d['item_class_id'],
                'tax_type_id'              => $d['tax_type_id'] ?? null,
                'equivalent_conversion'    => $d['equivalent_conversion'] ?? null,
                'gl_sales_account'         => $d['gl_sales_account'] ?? null,
                'gl_inventory_account'     => $d['gl_inventory_account'] ?? null,
                'gl_cost_of_sales_account' => $d['gl_cost_of_sales_account'] ?? null,
                'input_vat_account'        => $d['input_vat_account'] ?? null,
                'output_vat_account'       => $d['output_vat_account'] ?? null,
                'minimum_stock'            => $d['minimum_stock'] ?? 0,
                'reorder_quantity'         => $d['reorder_quantity'] ?? 0,
                'life_type'                => $d['life_type'] ?? 'infinite',
                'life_date'                => ($d['life_type'] ?? '') === 'date' ? $d['life_date'] : null,
                'life_value'               => ($d['life_type'] ?? '') === 'duration' ? $d['life_value'] : null,
                'life_unit'                => ($d['life_type'] ?? '') === 'duration' ? $d['life_unit'] : null,
                'serial_label'             => $d['serial_label'] ?? null,
                'sold_by_amount'           => !empty($d['sold_by_amount']) ? 1 : 0,
                'sold_by_qty'              => (!empty($d['sold_by_qty']) || empty($d['sold_by_amount'])) ? 1 : 0,   // at least one
                'warranty_value'           => $d['warranty_value'] ?? null,
                'warranty_unit'            => $d['warranty_unit'] ?? null,
                'service_rate'             => $d['service_rate'] ?? null,
                'service_duration_value'   => $d['service_duration_value'] ?? null,
                'service_duration_unit'    => $d['service_duration_unit'] ?? null,
                // first unit = default unit / price used on invoices
                'unit_type_id'             => $units->first()['unit_type_id'] ?? $item->unit_type_id,
                'price'                    => $units->first()['price'] ?? ($item->price ?? 0),
                'last_unit_cost'           => $units->first()['cost'] ?? ($item->last_unit_cost ?? 0),
                'is_active'                => 1,
                'added_by'                 => $addedBy,
            ], $itemCols))->save();

            // name changed → rename this product's own accounts in the Charts of Account
            if ($oldName !== null && trim($oldName) !== trim((string) $d['description'])) {
                $this->coaFollowName($addedBy, $item, $oldName, (string) $d['description']);
            }

            // units: update / add, and remove the ones deleted in the popup
            $keep = [];
            foreach ($units as $row) {
                $unit = !empty($row['id'])
                    ? ProductUnit::where('id', $row['id'])->where('product_id', $item->id)->first()
                    : null;
                $oldPrice = $unit ? (float) $unit->price : null;
                $unit ??= new ProductUnit();

                $unit->forceFill([
                    'product_id'   => $item->id,
                    'user_id'      => $addedBy,
                    'unit_type_id' => $row['unit_type_id'],
                    'description'  => $row['value'] ?? null,
                    'price'        => $row['price'] ?? 0,
                    'cost'         => $row['cost'] ?? 0,
                ])->save();
                $keep[] = $unit->id;

                // price history: new unit or price changed (old SavePriceHistory)
                $newPrice = (float) ($row['price'] ?? 0);
                if ($oldPrice === null || abs($oldPrice - $newPrice) > 0.00001) {
                    PriceHistory::create(['item_id' => $item->id, 'price' => $newPrice]);
                }
            }
            ProductUnit::where('product_id', $item->id)->whereNotIn('id', $keep ?: [0])->delete();

            // per Item Class (only the list the popup sent is changed)
            if (array_key_exists('variants', $d) && $hasTable('m_item_variants')) {
                $this->pcSync('m_item_variants', $item->id, $addedBy, $d['variants'] ?? [], fn ($r, $i) => [
                    'size' => $r['size'] ?? null, 'color' => $r['color'] ?? null, 'sku' => $r['sku'] ?? null,
                    'price' => $r['price'] ?? null, 'is_active' => !empty($r['is_active']) ? 1 : 0, 'sort_order' => $i,
                ]);
            }
            if (array_key_exists('serials', $d) && $hasTable('m_item_serials')) {
                $this->pcSync('m_item_serials', $item->id, $addedBy, $d['serials'] ?? [], fn ($r) => [
                    'serial_no' => trim($r['serial_no']), 'status' => $r['status'] ?? 'In stock', 'remarks' => $r['remarks'] ?? null,
                ]);
            }
            if (array_key_exists('components', $d) && $hasTable('m_item_components')) {
                // unit + unit qty only once the migration added the columns
                $unitCols = Schema::connection((new Items)->getConnectionName())->hasColumn('m_item_components', 'unit_type_id');
                $this->pcSync('m_item_components', $item->id, $addedBy, $d['components'] ?? [], fn ($r, $i) => [
                    'component_item_id' => (int) $r['component_item_id'], 'quantity' => $r['quantity'], 'sort_order' => $i,
                ] + ($unitCols ? [
                    'unit_type_id' => !empty($r['unit_type_id']) ? (int) $r['unit_type_id'] : null,
                    'unit_qty'     => isset($r['unit_qty']) && (float) $r['unit_qty'] > 0 ? (float) $r['unit_qty'] : 1,
                ] : []) + (Schema::connection((new Items)->getConnectionName())->hasColumn('m_item_components', 'unit_cost') ? [
                    'unit_cost'    => isset($r['unit_cost']) && $r['unit_cost'] !== '' && $r['unit_cost'] !== null ? (float) $r['unit_cost'] : null,
                ] : []));
            }
        });

        // images: thumbnail + slides (m_item_images). Only when the popup sent image_order (other pages keep the old single image)
        $imageError = null;
        if (array_key_exists('image_order', $d) && Schema::connection($conn)->hasTable('m_item_images')) {
            $imageError = $this->saveImages($request, $item->id, $addedBy, $d['image_order'] ?? [], $d['image_thumb'] ?? null);
        } elseif ($request->hasFile('image')) {
            // old single image (Product_Image/{UserID}_{ID})
            try {
                Storage::disk('s3')->putFileAs('Product_Image', $request->file('image'), "{$addedBy}_{$item->id}");
            } catch (\Throwable $e) {
                report($e);
                $imageError = 'Product saved, but the image upload failed.';
            }
        }

        return response()->json([
            'message'     => $id ? 'Product successfully updated' : 'Product successfully saved',
            'id'          => $item->id,
            'image_error' => $imageError,
        ]);
    }

    /* ---------- images (thumbnail + slides) ---------- */

    private function imgs()
    {
        return DB::connection((new Items)->getConnectionName())->table('m_item_images');
    }

    private function legacyKey(int $addedBy, int $id): ?string
    {
        try {
            $disk = Storage::disk('s3');
            foreach (["Product_Image/{$addedBy}_{$id}", "Product_Image/{$addedBy}_{$id}.webp"] as $key) {
                if ($disk->exists($key)) return $key;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        return null;
    }

    /** image_order: ["12", "new:0", "0" (= old single image), ...]  ·  image_thumb: one of those */
    private function saveImages(Request $request, int $itemId, int $addedBy, array $order, ?string $thumb): ?string
    {
        $files = $request->file('images', []);
        $existing = $this->imgs()->where('item_id', $itemId)->where('added_by', $addedBy)->get()->keyBy('id');
        $hadRows = $existing->isNotEmpty();
        $keepIds = [];
        $failed = 0;
        $pos = 0;
        $thumbId = null;

        foreach ($order as $tok) {
            $id = null;
            if (str_starts_with($tok, 'new:')) {
                $file = $files[(int) substr($tok, 4)] ?? null;
                if (!$file) continue;
                try {
                    $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
                    $key = Storage::disk('s3')->putFileAs('Product_Image', $file, "{$addedBy}_{$itemId}_" . uniqid() . ".{$ext}");
                    if (!$key) throw new \RuntimeException('upload failed');
                    $id = $this->imgs()->insertGetId(['item_id' => $itemId, 'added_by' => $addedBy, 'path' => $key, 'sort_order' => $pos, 'is_thumbnail' => 0, 'created_at' => now(), 'updated_at' => now()]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;
                    continue;
                }
            } elseif ($tok === '0') {
                // the old single image becomes a row (the file stays where it is)
                if ($hadRows || !($key = $this->legacyKey($addedBy, $itemId))) continue;
                $id = $this->imgs()->insertGetId(['item_id' => $itemId, 'added_by' => $addedBy, 'path' => $key, 'sort_order' => $pos, 'is_thumbnail' => 0, 'created_at' => now(), 'updated_at' => now()]);
            } elseif ($existing->has((int) $tok)) {
                $id = (int) $tok;
                $this->imgs()->where('id', $id)->update(['sort_order' => $pos, 'updated_at' => now()]);
            }
            if (!$id) continue;
            $keepIds[] = $id;
            if ($tok === $thumb) $thumbId = $id;
            $pos++;
        }

        // removed in the popup → delete rows + files
        $gone = $existing->keys()->diff($keepIds);
        if ($gone->isNotEmpty()) {
            try { Storage::disk('s3')->delete($existing->only($gone->all())->pluck('path')->all()); } catch (\Throwable $e) { report($e); }
            $this->imgs()->whereIn('id', $gone->all())->delete();
        }
        // old single image removed (it was never a row)
        if (!$hadRows && !in_array('0', $order, true) && ($key = $this->legacyKey($addedBy, $itemId))) {
            try { Storage::disk('s3')->delete($key); } catch (\Throwable $e) { report($e); }
        }

        // thumbnail = the one picked in Media (the others are slides)
        $this->imgs()->where('item_id', $itemId)->update(['is_thumbnail' => 0]);
        if ($thumbId) $this->imgs()->where('id', $thumbId)->update(['is_thumbnail' => 1]);

        return $failed ? "Product saved, but {$failed} image" . ($failed === 1 ? '' : 's') . ' failed to upload.' : null;
    }

    /* GET /api/products/{id}/images   → [{ id, is_thumbnail }]  (id 0 = the old single image) */
    public function productImages(Request $request, int $id)
    {
        $addedBy = $this->addedByFor($request);
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);

        $rows = $this->imgs()->where('item_id', $id)->where('added_by', $addedBy)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'is_thumbnail']);
        if ($rows->isEmpty()) {
            return response()->json($this->legacyKey($addedBy, $id) ? [['id' => 0, 'is_thumbnail' => true]] : []);
        }
        return response()->json($rows->map(fn ($r) => ['id' => $r->id, 'is_thumbnail' => (bool) $r->is_thumbnail]));
    }

    /* GET /api/products/{id}/images/{imageId} */
    public function productImageFile(Request $request, int $id, int $imageId)
    {
        $addedBy = $this->addedByFor($request);
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);
        if ($imageId === 0) return $this->productImage($request, $id);

        $path = $this->imgs()->where('id', $imageId)->where('item_id', $id)->where('added_by', $addedBy)->value('path');
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('s3');
        return $path && $disk->exists($path) ? $disk->response($path) : response()->json(['message' => 'No image'], 404);
    }

    /* ---------- per Item Class: variants · serial numbers · components ---------- */

    private function pcTable(string $table)
    {
        return DB::connection((new Items)->getConnectionName())->table($table);
    }

    /* GET /api/products/{id}/details → { variants, serials, components } */
    public function productClassDetails(Request $request, int $id)
    {
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);
        $has = fn ($t) => Schema::connection((new Items)->getConnectionName())->hasTable($t);

        return response()->json([
            'variants' => $has('m_item_variants') ? $this->pcTable('m_item_variants')->where('item_id', $id)
                ->orderBy('sort_order')->orderBy('id')->get(['id', 'size', 'color', 'sku', 'price', 'is_active']) : [],
            'serials' => $has('m_item_serials') ? $this->pcTable('m_item_serials')->where('item_id', $id)
                ->orderByDesc('id')->get(['id', 'serial_no', 'status', 'remarks']) : [],
            'components' => $has('m_item_components') ? $this->pcTable('m_item_components as C')
                ->leftJoin('m_items as I', 'I.id', '=', 'C.component_item_id')
                ->where('C.item_id', $id)->orderBy('C.sort_order')->orderBy('C.id')
                ->get(array_merge(['C.id', 'C.component_item_id', 'C.quantity', 'I.item_code', 'I.description', 'I.last_unit_cost'],
                    Schema::connection((new Items)->getConnectionName())->hasColumn('m_item_components', 'unit_type_id') ? ['C.unit_type_id', 'C.unit_qty'] : [],
                    Schema::connection((new Items)->getConnectionName())->hasColumn('m_item_components', 'unit_cost') ? ['C.unit_cost'] : [])) : [],
        ]);
    }

    /** problems in variants / serials / components before saving (null = ok) */
    private function pcCheck(array $d, int $addedBy, ?int $id): ?string
    {
        $seen = [];
        foreach ($d['variants'] ?? [] as $v) {
            $size = trim((string) ($v['size'] ?? ''));
            $color = trim((string) ($v['color'] ?? ''));
            if ($size === '' && $color === '') return 'Variants: every row needs a size or a color.';
            $k = mb_strtolower("{$size}|{$color}");
            if (isset($seen[$k])) return 'Variants: ' . trim("{$size} / {$color}", ' /') . ' is listed twice.';
            $seen[$k] = true;
        }
        $seen = [];
        foreach ($d['serials'] ?? [] as $s) {
            $k = mb_strtoupper(trim((string) $s['serial_no']));
            if (isset($seen[$k])) return "Serial Numbers: {$s['serial_no']} is listed twice.";
            $seen[$k] = true;
        }
        $ids = collect($d['components'] ?? [])->pluck('component_item_id')->map(fn ($x) => (int) $x);
        if ($ids->isNotEmpty()) {
            if ($ids->duplicates()->isNotEmpty()) return 'Components: an item is listed twice.';
            if ($id && $ids->contains($id)) return "Components: a product can't be a component of itself.";
            $own = Items::where('added_by', $addedBy)->whereIn('id', $ids->all())->count();
            if ($own !== $ids->unique()->count()) return 'Components: an item was not found in your products.';
        }
        return null;
    }

    /** delete the rows removed in the popup, update the ones that came back (by id), add the new ones */
    private function pcSync(string $table, int $itemId, int $addedBy, array $rows, callable $map): void
    {
        $have = array_map('intval', $this->pcTable($table)->where('item_id', $itemId)->pluck('id')->all());
        $back = array_values(array_intersect($have, array_map(fn ($r) => (int) ($r['id'] ?? 0), $rows)));
        // removed first, so a serial typed again after removing it doesn't hit the unique key
        $this->pcTable($table)->where('item_id', $itemId)->whereNotIn('id', $back ?: [0])->delete();
        $now = now();
        foreach (array_values($rows) as $i => $r) {
            $vals = $map($r, $i) + ['item_id' => $itemId, 'added_by' => $addedBy, 'updated_at' => $now];
            $rid = (int) ($r['id'] ?? 0);
            if ($rid && in_array($rid, $back, true)) $this->pcTable($table)->where('id', $rid)->update($vals);
            else $this->pcTable($table)->insert($vals + ['created_at' => $now]);
        }
    }

    /* DELETE /api/products/{id} */
    public function destroyProduct(Request $request, int $id)
    {
        $addedBy = $this->addedByFor($request);
        $item = $this->ownItem($request, $id);
        if (!$item) return response()->json(['message' => 'Product not found.'], 404);

        if (SalesInvoiceDetail::where('added_by', $addedBy)->where('item_id', $id)->exists()) {
            return response()->json(['message' => "{$item->item_code} is used in invoices. It can't be deleted."], 422);
        }

        $conn = (new Items)->getConnectionName();
        if (Schema::connection($conn)->hasTable('m_item_components')
            && $this->pcTable('m_item_components')->where('component_item_id', $id)->exists()) {
            return response()->json(['message' => "{$item->item_code} is a component of an Assembly. Remove it there first."], 422);
        }

        $imgPaths = $this->imgs()->where('item_id', $id)->where('added_by', $addedBy)->pluck('path')->all();

        // this product's own accounts ("Sales - NAME" …) – removed with it when nothing else uses them
        $ownAccts = $this->coaOwnAccounts($addedBy, $item, (string) $item->description);
        $keptAccts = [];

        (new Items)->getConnection()->transaction(function () use ($item, $addedBy, $ownAccts, &$keptAccts) {
            $keptAccts = $this->coaRemove($addedBy, (int) $item->id, $ownAccts);
            ProductUnit::where('product_id', $item->id)->delete();
            foreach (['m_item_variants', 'm_item_serials', 'm_item_components'] as $t) {
                if (Schema::connection((new Items)->getConnectionName())->hasTable($t)) $this->pcTable($t)->where('item_id', $item->id)->delete();
            }
            $item->delete();
        });
        $this->imgs()->where('item_id', $id)->where('added_by', $addedBy)->delete();

        try {
            Storage::disk('s3')->delete(array_merge(["Product_Image/{$addedBy}_{$id}", "Product_Image/{$addedBy}_{$id}.webp"], $imgPaths));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => 'Product successfully deleted' . ($keptAccts
                ? ' · kept in Charts of Account (still used): ' . implode(', ', $keptAccts)
                : ($ownAccts ? ' · its accounts were removed from the Charts of Account' : '')),
        ]);
    }

    /* ---------- the product's own accounts in the Charts of Account ----------
       A new product gets "Sales - NAME" (4xxxx), "Inventory - NAME" (1xxxx) and "Cost of Sales - NAME" (5xxxx).
       They are the product's own when the name matches the product. Input / Output VAT are shared → never touched. */
    private const OWN_ACCTS = [
        'gl_sales_account'         => 'Sales',
        'gl_inventory_account'     => 'Inventory',
        'gl_cost_of_sales_account' => 'Cost of Sales',
    ];

    private function coaNorm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/\s*[-\x{2013}\x{2014}]\s*/u', ' - ', $s))));
    }

    /** [code => prefix] of this product's own accounts (code on the product + name "Prefix - NAME") */
    private function coaOwnAccounts(int $addedBy, Items $item, string $name): array
    {
        if (!Schema::hasTable('m_charts_of_account')) return [];
        $out = [];
        foreach (self::OWN_ACCTS as $col => $prefix) {
            $code = trim((string) ($item->{$col} ?? ''));
            if ($code === '') continue;
            $acct = DB::table('m_charts_of_account')->where('added_by', $addedBy)->where('account_code', $code)->value('account_name');
            if ($acct !== null && $this->coaNorm($acct) === $this->coaNorm("{$prefix} - {$name}")) $out[$code] = $prefix;
        }
        return $out;
    }

    /** another product also uses this account → it isn't this product's alone */
    private function coaSharedWith(int $addedBy, int $itemId, string $code): bool
    {
        return Items::where('added_by', $addedBy)->where('id', '<>', $itemId)
            ->where(function ($q) use ($code) {
                foreach (array_keys(self::OWN_ACCTS) as $col) $q->orWhere($col, $code);
            })->exists();
    }

    /** product renamed → "Sales - OLD" becomes "Sales - NEW" (only accounts no other product uses) */
    private function coaFollowName(int $addedBy, Items $item, string $oldName, string $newName): void
    {
        foreach ($this->coaOwnAccounts($addedBy, $item, $oldName) as $code => $prefix) {
            if ($this->coaSharedWith($addedBy, (int) $item->id, (string) $code)) continue;
            $name = mb_substr("{$prefix} - " . trim($newName), 0, 150);
            DB::table('m_charts_of_account')->where('added_by', $addedBy)->where('account_code', $code)
                ->update(array_filter(['account_name' => $name, 'updated_at' => Schema::hasColumn('m_charts_of_account', 'updated_at') ? now() : null]));
        }
    }

    /** an account with entries (invoices, bills, journals, POs …) or sub-accounts stays */
    private function coaInUse(int $addedBy, string $code): bool
    {
        if (DB::table('m_charts_of_account')->where('added_by', $addedBy)->where('root_name', $code)->exists()) return true;
        foreach ([
            't_sales_invoice_master', 't_sales_invoice_detail', 't_purchase_expense_master', 't_purchase_expense_detail',
            't_porder_master', 't_porder_detail', 't_sales_order_master', 't_sales_order_detail',
            't_general_journal', 't_general_journal_detail', 't_journal_detail',
        ] as $t) {
            if (!Schema::hasTable($t) || !Schema::hasColumn($t, 'account_code')) continue;
            $q = DB::table($t)->where('account_code', $code);
            if (Schema::hasColumn($t, 'added_by')) $q->where('added_by', $addedBy);
            if ($q->exists()) return true;
        }
        return false;
    }

    /** product deleted → remove its own accounts that nothing else uses; returns the codes that were kept */
    private function coaRemove(int $addedBy, int $itemId, array $own): array
    {
        $kept = [];
        foreach ($own as $code => $prefix) {
            $code = (string) $code;
            if ($this->coaSharedWith($addedBy, $itemId, $code) || $this->coaInUse($addedBy, $code)) { $kept[] = $code; continue; }
            DB::table('m_charts_of_account')->where('added_by', $addedBy)->where('account_code', $code)->delete();
        }
        return $kept;
    }

    /* GET /api/products/{id}/image */
    public function productImage(Request $request, int $id)
    {
        $addedBy = $this->addedByFor($request);
        if (!$this->ownItem($request, $id)) return response()->json(['message' => 'Product not found.'], 404);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('s3');

        // thumbnail from m_item_images, else the old single image
        $thumb = $this->imgs()->where('item_id', $id)->where('added_by', $addedBy)
            ->orderByDesc('is_thumbnail')->orderBy('sort_order')->value('path');
        if ($thumb && $disk->exists($thumb)) return $disk->response($thumb);

        foreach (["Product_Image/{$addedBy}_{$id}", "Product_Image/{$addedBy}_{$id}.webp"] as $key) {
            if ($disk->exists($key)) return $disk->response($key);
        }
        return response()->json(['message' => 'No image'], 404);
    }

    /* ---------- beginning balances ---------- */

    /* GET /api/products/beginning?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function begBalances(Request $request)
    {
        $d = $request->validate([
            'from' => ['required', 'date'],
            'to'   => ['required', 'date'],
        ]);
        $addedBy = $this->addedByFor($request);
        $period  = "{$d['from']} to {$d['to']}";

        $begs = BegBalanceProduct::where('added_by', $addedBy)
            ->where('account_period', $period)
            ->get()
            ->keyBy('item_id');

        $rows = Items::where('added_by', $addedBy)->orderBy('item_code')->get(['id', 'item_code', 'description']);

        return response()->json($rows->map(fn ($i) => [
            'item_id'     => $i->id,
            'item_code'   => $i->item_code,
            'description' => $i->description,
            'beg_id'      => $begs[$i->id]->id ?? null,
            'quantity'    => (float) ($begs[$i->id]->quantity ?? 0),
            'unit_cost'   => (float) ($begs[$i->id]->unit_cost ?? 0),
            'total_cost'  => (float) ($begs[$i->id]->total_cost ?? 0),
        ])->values());
    }

    /* POST /api/products/beginning */
    public function saveBegBalance(Request $request)
    {
        $d = $request->validate([
            'item_id'   => ['required', 'integer'],
            'quantity'  => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'from'      => ['required', 'date'],
            'to'        => ['required', 'date'],
        ]);
        $addedBy = $this->addedByFor($request);

        if (!$this->ownItem($request, (int) $d['item_id'])) {
            return response()->json(['message' => 'Product not found.'], 404);
        }

        $period = "{$d['from']} to {$d['to']}";
        BegBalanceProduct::updateOrCreate(
            ['item_id' => $d['item_id'], 'added_by' => $addedBy, 'account_period' => $period],
            [
                'quantity'       => $d['quantity'],
                'unit_cost'      => $d['unit_cost'],
                'total_cost'     => $this->r4($d['quantity'] * $d['unit_cost']),
                'declared_month' => substr($d['from'], 0, 7),
            ]
        );

        return response()->json(['message' => 'Beginning balance saved']);
    }
}