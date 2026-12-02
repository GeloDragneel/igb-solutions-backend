<?php

use App\Models\Items;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products: Item Life (infinite / expiration date / duration) + multiple images (thumbnail + slides)
 */
return new class extends Migration
{
    private function schema()
    {
        return Schema::connection((new Items)->getConnectionName());
    }

    public function up(): void
    {
        $s = $this->schema();

        $s->table('m_items', function (Blueprint $t) use ($s) {
            // infinite | date | duration
            if (!$s->hasColumn('m_items', 'life_type'))  $t->string('life_type', 10)->default('infinite');
            if (!$s->hasColumn('m_items', 'life_date'))  $t->date('life_date')->nullable();          // expiration date
            if (!$s->hasColumn('m_items', 'life_value')) $t->unsignedInteger('life_value')->nullable(); // e.g. 6
            if (!$s->hasColumn('m_items', 'life_unit'))  $t->string('life_unit', 10)->nullable();     // days | weeks | months | years
        });

        if (!$s->hasTable('m_item_images')) {
            $s->create('m_item_images', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('item_id')->index();
                $t->unsignedBigInteger('added_by')->index();
                $t->string('path', 255);                       // S3 key
                $t->unsignedInteger('sort_order')->default(0);
                $t->boolean('is_thumbnail')->default(false);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        $s = $this->schema();
        $s->dropIfExists('m_item_images');
        $s->table('m_items', function (Blueprint $t) use ($s) {
            foreach (['life_type', 'life_date', 'life_value', 'life_unit'] as $c) {
                if ($s->hasColumn('m_items', $c)) $t->dropColumn($c);
            }
        });
    }
};
