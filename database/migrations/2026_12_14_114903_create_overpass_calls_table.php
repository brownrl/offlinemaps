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
        Schema::create('overpass_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_processing_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 24)->default('started')->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('response_bytes')->nullable();
            $table->unsignedInteger('retry_after_seconds')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('osm_timestamp')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index('started_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('overpass_calls');
    }
};
