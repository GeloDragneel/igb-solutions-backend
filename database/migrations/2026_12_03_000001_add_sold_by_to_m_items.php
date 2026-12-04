<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// m_items: Sold by – Quantity and/or Fixed amount (₱)  (e.g. gas is bought by amount, not by liters)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            if (!Schema::hasColumn('m_items', 'sold_by_qty')) $t->boolean('sold_by_qty')->default(true);
            if (!Schema::hasColumn('m_items', 'sold_by_amount')) $t->boolean('sold_by_amount')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            $t->dropColumn(['sold_by_qty', 'sold_by_amount']);
        });
    }
};
