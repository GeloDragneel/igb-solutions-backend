<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// m_items: how the item is sold on invoices – qty (default) · both (qty or peso amount) · amount (peso amount, e.g. gas)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            if (!Schema::hasColumn('m_items', 'sell_by')) $t->string('sell_by', 10)->default('qty');
            if (!Schema::hasColumn('m_items', 'quick_amounts')) $t->string('quick_amounts', 255)->nullable();   // "100,200,500,1000"
            if (!Schema::hasColumn('m_items', 'sell_unit')) $t->string('sell_unit', 10)->nullable();            // L · kg · m
            if (!Schema::hasColumn('m_items', 'quick_qtys')) $t->string('quick_qtys', 255)->nullable();         // "1,2,5,10"
        });
    }

    public function down(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            $t->dropColumn(['sell_by', 'quick_amounts', 'sell_unit', 'quick_qtys']);
        });
    }
};
