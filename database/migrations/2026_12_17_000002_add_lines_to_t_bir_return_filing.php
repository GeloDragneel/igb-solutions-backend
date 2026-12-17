<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// BIR Return → FILE & SUBMITTED keeps its entry here (draft); it goes to the General Journal on the first Pay
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_bir_return_filing') || Schema::hasColumn('t_bir_return_filing', 'lines')) return;
        Schema::table('t_bir_return_filing', function (Blueprint $t) {
            $t->longText('lines')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('t_bir_return_filing', 'lines')) {
            Schema::table('t_bir_return_filing', fn (Blueprint $t) => $t->dropColumn('lines'));
        }
    }
};
