<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Setup → Courier */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('m_courier')) return;
        Schema::create('m_courier', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('client_id')->index();
            $t->string('code', 30)->nullable();
            $t->string('description', 150);
            $t->timestamp('timestamp')->useCurrent();
            $t->index(['client_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('m_courier');
    }
};
