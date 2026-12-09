<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Inventory → Variance: each adjustment gets its own debit / credit entry
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t_inventory_adjustment', function (Blueprint $t) {
            if (!Schema::hasColumn('t_inventory_adjustment', 'debit_account')) $t->string('debit_account', 20)->nullable();
            if (!Schema::hasColumn('t_inventory_adjustment', 'credit_account')) $t->string('credit_account', 20)->nullable();
            if (!Schema::hasColumn('t_inventory_adjustment', 'unit_cost')) $t->decimal('unit_cost', 18, 4)->default(0);
            if (!Schema::hasColumn('t_inventory_adjustment', 'amount')) $t->decimal('amount', 18, 4)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('t_inventory_adjustment', function (Blueprint $t) {
            foreach (['amount', 'unit_cost', 'credit_account', 'debit_account'] as $c) {
                if (Schema::hasColumn('t_inventory_adjustment', $c)) $t->dropColumn($c);
            }
        });
    }
};
