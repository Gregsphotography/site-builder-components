<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_builder_media_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('optimize')->default(true);
            $table->boolean('keep_original')->default(true);
            $table->unsignedBigInteger('write_version')->default(0);
        });

        DB::table('site_builder_media_settings')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('site_builder_media_settings');
    }
};
