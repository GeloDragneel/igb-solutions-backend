<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Assembly components: a typed Unit Cost (null = last unit cost × the unit's size)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('m_item_components') || Schema::hasColumn('m_item_components', 'unit_cost')) return;
        Schema::table('m_item_components', function (Blueprint $t) {
            $t->decimal('unit_cost', 18, 4)->nullable()->after('unit_qty');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('m_item_components') && Schema::hasColumn('m_item_components', 'unit_cost')) {
            Schema::table('m_item_components', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
        }
    }
};
