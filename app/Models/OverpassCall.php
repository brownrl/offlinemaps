<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OverpassCall extends Model
{
    protected $fillable = [
        'map_processing_batch_id', 'status', 'http_status', 'response_bytes', 'retry_after_seconds',
        'started_at', 'completed_at', 'duration_ms', 'osm_timestamp', 'error_message',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'http_status' => 'integer',
            'response_bytes' => 'integer',
            'retry_after_seconds' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(MapProcessingBatch::class, 'map_processing_batch_id');
    }
}
