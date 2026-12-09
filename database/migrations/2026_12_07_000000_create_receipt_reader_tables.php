<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // what each vendor's receipts are booked to (learned from saved scans)
        if (!Schema::hasTable('m_receipt_reader_memory')) {
            Schema::create('m_receipt_reader_memory', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('added_by')->index();
                $t->string('vendor_key', 140);            // tin:123456789 · name:SAVEMORE SUPERMARKET
                $t->string('text_key', 120)->default(''); // item text on the receipt ('' = the vendor's usual account)
                $t->unsignedBigInteger('vendor_id')->nullable();
                $t->unsignedBigInteger('item_id')->nullable();
                $t->string('account_code', 30)->nullable();
                $t->unsignedInteger('hits')->default(1);
                $t->timestamps();
                $t->unique(['added_by', 'vendor_key', 'text_key'], 'rr_memory_unique');
            });
        }
        // read vs saved – to see how good the reader is and to train your own model later
        if (!Schema::hasTable('t_receipt_reader_feedback')) {
            Schema::create('t_receipt_reader_feedback', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('added_by')->index();
                $t->string('vendor_key', 140)->nullable();
                $t->string('reference_no', 60)->nullable();
                $t->longText('read_json')->nullable();
                $t->longText('saved_json')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_receipt_reader_feedback');
        Schema::dropIfExists('m_receipt_reader_memory');
    }
};
