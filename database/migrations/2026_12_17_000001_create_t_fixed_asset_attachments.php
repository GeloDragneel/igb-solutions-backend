<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Fixed Asset Management: several files per asset (S3 folder Fixed_Asset)
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_fixed_asset_attachments')) return;
        Schema::create('t_fixed_asset_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('asset_id')->index();
            $t->string('file_name', 255); // name as uploaded
            $t->string('s3_key', 500); // Fixed_Asset/<asset id>-<time>-<name>
            $t->unsignedBigInteger('size')->default(0);
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('added_by')->index(); // client login (same as t_fixed_assets.added_by)
            $t->string('uploaded_by', 150)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_fixed_asset_attachments');
    }
};
