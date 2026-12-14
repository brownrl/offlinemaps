<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('h3_cells', function (Blueprint $table) {
            $table->string('h3_index', 15)->primary();
            $table->unsignedTinyInteger('resolution')->default(7);
            $table->string('status', 24)->default('missing')->index();
            $table->foreignId('map_processing_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tile_disk', 64)->nullable();
            $table->text('tile_path')->nullable();
            $table->text('tile_url')->nullable();
            $table->unsignedBigInteger('tile_size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->unsignedSmallInteger('format_version')->default(1);
            $table->unsignedSmallInteger('style_version')->default(1);
            $table->string('osm_timestamp')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_requested_at')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->unsignedInteger('processing_time_ms')->nullable();
            $table->timestamp('retry_after_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index('last_requested_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('h3_cells');
    }
};
