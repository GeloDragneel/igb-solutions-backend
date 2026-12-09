<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Products → "Sold by": Quantity and/or Fixed amount (₱)  (e.g. gas is bought by amount, not by liters)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            if (!Schema::hasColumn('m_items', 'sold_by_qty')) $t->boolean('sold_by_qty')->default(1);
            if (!Schema::hasColumn('m_items', 'sold_by_amount')) $t->boolean('sold_by_amount')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            if (Schema::hasColumn('m_items', 'sold_by_amount')) $t->dropColumn('sold_by_amount');
            if (Schema::hasColumn('m_items', 'sold_by_qty')) $t->dropColumn('sold_by_qty');
        });
    }
};