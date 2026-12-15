<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Every transaction line keeps its own Tax Type (m_tax_type) – the product's Tax Type is only the default
//   Sales · Purchase Order · Purchases / Expenses
return new class extends Migration
{
    private array $tables = ['t_sales_invoice_detail', 't_porder_detail', 't_purchase_expense_detail'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (!Schema::hasTable($table) || Schema::hasColumn($table, 'tax_type_id')) continue;
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedBigInteger('tax_type_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tax_type_id')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('tax_type_id'));
            }
        }
    }
};
