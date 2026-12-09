<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// unit types per client: client_id = the client's login (same as m_items.added_by) · NULL = shared by every client (the existing ones)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('m_unit_type') || Schema::hasColumn('m_unit_type', 'client_id')) return;
        Schema::table('m_unit_type', function (Blueprint $t) {
            $t->unsignedBigInteger('client_id')->nullable()->after('name')->index();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('m_unit_type') || !Schema::hasColumn('m_unit_type', 'client_id')) return;
        Schema::table('m_unit_type', function (Blueprint $t) {
            $t->dropIndex(['client_id']);
            $t->dropColumn('client_id');
        });
    }
};
