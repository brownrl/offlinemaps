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
        Schema::create('map_processing_batches', function (Blueprint $table) {
            $table->id();
            $table->string('status', 24)->default('queued')->index();
            $table->json('cell_ids');
            $table->unsignedSmallInteger('cell_count')->default(0);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->json('bounds')->nullable();
            $table->char('query_hash', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('processing_time_ms')->nullable();
            $table->string('osm_timestamp')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('map_processing_batches');
    }
};
