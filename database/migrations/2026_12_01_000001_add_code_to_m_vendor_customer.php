<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Setup → Customers / Vendors: Customer Code / Vendor Code (m_vendor_customer.code)
// existing records get a code right away: C-0001, C-0002 … / V-0001 … per account, in name order
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('m_vendor_customer', 'code')) {
            Schema::table('m_vendor_customer', function (Blueprint $t) {
                $t->string('code', 30)->nullable()->after('id');
                $t->index(['entry_by', 'user_type', 'code'], 'ix_vc_code');
            });
        }

        $groups = DB::table('m_vendor_customer')->whereNull('code')->select('entry_by', 'user_type')->distinct()->get();
        foreach ($groups as $g) {
            $prefix = strtolower((string) $g->user_type) === 'vendor' ? 'V-' : 'C-';
            $n = 0;
            DB::table('m_vendor_customer')->where('entry_by', $g->entry_by)->where('user_type', $g->user_type)
                ->whereNull('code')->orderBy('name')->orderBy('id')->select('id')
                ->chunkById(500, function ($rows) use (&$n, $prefix) {
                    foreach ($rows as $r) {
                        DB::table('m_vendor_customer')->where('id', $r->id)->update(['code' => $prefix . str_pad((string) ++$n, 4, '0', STR_PAD_LEFT)]);
                    }
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('m_vendor_customer', 'code')) {
            Schema::table('m_vendor_customer', function (Blueprint $t) {
                $t->dropIndex('ix_vc_code');
                $t->dropColumn('code');
            });
        }
    }
};
