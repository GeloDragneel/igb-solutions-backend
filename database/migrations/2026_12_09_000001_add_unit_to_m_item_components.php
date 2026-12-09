<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Assembly components: the unit of each component (PC, BOX, LITER …) and its base units (1 BOX = 12)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('m_item_components')) return;
        Schema::table('m_item_components', function (Blueprint $t) {
            if (!Schema::hasColumn('m_item_components', 'unit_type_id')) $t->unsignedBigInteger('unit_type_id')->nullable()->after('quantity');
            if (!Schema::hasColumn('m_item_components', 'unit_qty')) $t->decimal('unit_qty', 18, 4)->default(1)->after('unit_type_id');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('m_item_components')) return;
        Schema::table('m_item_components', function (Blueprint $t) {
            if (Schema::hasColumn('m_item_components', 'unit_qty')) $t->dropColumn('unit_qty');
            if (Schema::hasColumn('m_item_components', 'unit_type_id')) $t->dropColumn('unit_type_id');
        });
    }
};
