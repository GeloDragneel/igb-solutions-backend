<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Multiple images per Sales / Purchases / Expenses / Purchase Order (besides the one Attachment) */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_transaction_images')) return;
        Schema::create('t_transaction_images', function (Blueprint $t) {
            $t->id();
            $t->string('module', 20);                       // sales | purchases | expenses | purchase-orders
            $t->unsignedBigInteger('trans_id');             // id of the invoice / PO
            $t->unsignedBigInteger('added_by');             // user client id
            $t->string('path', 255);                        // S3 key
            $t->string('file_name', 255)->nullable();       // original name
            $t->unsignedInteger('size')->default(0);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
            $t->index(['module', 'trans_id', 'added_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_transaction_images');
    }
};
