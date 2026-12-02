<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Setup → Products: details per Item Class
//   m_items             + serial_label, warranty (Serialized) · service rate / duration (Service)
//   m_item_variants     Master Stock Item: size × color → SKU, price, active
//   m_item_serials      Serialized Stock Item: serial numbers + status
//   m_item_components   Assembly: the items it is made of + quantity
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('m_items', function (Blueprint $t) {
            if (!Schema::hasColumn('m_items', 'serial_label')) $t->string('serial_label', 30)->nullable();
            if (!Schema::hasColumn('m_items', 'warranty_value')) $t->unsignedInteger('warranty_value')->nullable();
            if (!Schema::hasColumn('m_items', 'warranty_unit')) $t->string('warranty_unit', 10)->nullable();           // days | months | years
            if (!Schema::hasColumn('m_items', 'service_rate')) $t->string('service_rate', 20)->nullable();             // Per job | Per hour | …
            if (!Schema::hasColumn('m_items', 'service_duration_value')) $t->decimal('service_duration_value', 10, 2)->nullable();
            if (!Schema::hasColumn('m_items', 'service_duration_unit')) $t->string('service_duration_unit', 10)->nullable(); // minutes | hours | days
        });

        if (!Schema::hasTable('m_item_variants')) {
            Schema::create('m_item_variants', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('item_id')->index();
                $t->unsignedBigInteger('added_by')->default(0);
                $t->string('size', 50)->nullable();
                $t->string('color', 50)->nullable();
                $t->string('sku', 100)->nullable();
                $t->decimal('price', 15, 4)->nullable();        // null = same as the product price
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('m_item_serials')) {
            Schema::create('m_item_serials', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('item_id');
                $t->unsignedBigInteger('added_by')->default(0);
                $t->string('serial_no', 100);
                $t->string('status', 20)->default('In stock');  // In stock | Sold | Defective | Returned
                $t->string('remarks', 255)->nullable();
                $t->timestamps();
                $t->unique(['item_id', 'serial_no']);
            });
        }
        if (!Schema::hasTable('m_item_components')) {
            Schema::create('m_item_components', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('item_id')->index();            // the assembly
                $t->unsignedBigInteger('added_by')->default(0);
                $t->unsignedBigInteger('component_item_id')->index();  // m_items.id that goes into it
                $t->decimal('quantity', 15, 4)->default(1);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('m_item_components');
        Schema::dropIfExists('m_item_serials');
        Schema::dropIfExists('m_item_variants');
        Schema::table('m_items', function (Blueprint $t) {
            $t->dropColumn(['serial_label', 'warranty_value', 'warranty_unit', 'service_rate', 'service_duration_value', 'service_duration_unit']);
        });
    }
};
