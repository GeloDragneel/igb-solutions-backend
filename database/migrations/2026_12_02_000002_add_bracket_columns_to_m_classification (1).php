<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// m_classification: the bracket as real columns (the long text stays in description)
//   sales_min ≤ annual gross sales < sales_max   (sales_max NULL = no upper limit)
//   a client whose sales reach sales_max must move to the next bracket
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_classification', function (Blueprint $t) {
            if (!Schema::hasColumn('m_classification', 'sort_order')) $t->unsignedInteger('sort_order')->default(0)->after('name');
            if (!Schema::hasColumn('m_classification', 'sales_min')) $t->decimal('sales_min', 18, 2)->default(0)->after('sort_order');
            if (!Schema::hasColumn('m_classification', 'sales_max')) $t->decimal('sales_max', 18, 2)->nullable()->after('sales_min');
            if (!Schema::hasColumn('m_classification', 'taxpayer_type')) $t->string('taxpayer_type', 100)->nullable()->after('sales_max');
            if (!Schema::hasColumn('m_classification', 'employees_min')) $t->unsignedInteger('employees_min')->nullable()->after('taxpayer_type');
            if (!Schema::hasColumn('m_classification', 'employees_max')) $t->unsignedInteger('employees_max')->nullable()->after('employees_min');
        });

        // fill from what the description says (matched by name, not id)
        $rows = [
            'NANO'   => [1, 0,             300000,        null,                                   1,    3],
            'MICRO'  => [2, 300000,        3000000,       'Percentage tax filer (Non-VAT)',       null, null],
            'SMALL'  => [3, 3000000,       20000000,      'VAT Tax Filer (VAT)',                  null, null],
            'MEDIUM' => [4, 20000000,      1000000000,    'VAT Tax Filer (VAT)',                  null, null],
            'LARGE'  => [5, 1000000000,    null,          'VAT Tax Filer (VAT)',                  null, null],
        ];
        foreach ($rows as $name => [$sort, $min, $max, $type, $eMin, $eMax]) {
            DB::table('m_classification')->whereRaw('UPPER(TRIM(name)) = ?', [$name])->update([
                'sort_order' => $sort, 'sales_min' => $min, 'sales_max' => $max,
                'taxpayer_type' => $type, 'employees_min' => $eMin, 'employees_max' => $eMax,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('m_classification', function (Blueprint $t) {
            $t->dropColumn(['sort_order', 'sales_min', 'sales_max', 'taxpayer_type', 'employees_min', 'employees_max']);
        });
    }
};
