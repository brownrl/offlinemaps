<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class H3Cell extends Model
{
    protected $primaryKey = 'h3_index';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'h3_index', 'resolution', 'status', 'map_processing_batch_id', 'tile_disk', 'tile_path',
        'tile_url', 'tile_size_bytes', 'sha256', 'format_version', 'style_version', 'osm_timestamp',
        'generated_at', 'expires_at', 'last_requested_at', 'processing_started_at',
        'processing_time_ms', 'retry_after_at', 'error_message',
    ];

    protected function casts(): array
    {
        return [
            'resolution' => 'integer',
            'tile_size_bytes' => 'integer',
            'format_version' => 'integer',
            'style_version' => 'integer',
            'generated_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_requested_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'processing_time_ms' => 'integer',
            'retry_after_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(MapProcessingBatch::class, 'map_processing_batch_id');
    }

    public function hasTile(): bool
    {
        return filled($this->tile_path) && filled($this->tile_url);
    }

    public function hasCurrentTile(): bool
    {
        return $this->hasTile()
            && $this->format_version === (int) config('maps.format_version', 1)
            && $this->style_version === (int) config('maps.style_version', 1);
    }

    public function tileIsStale(): bool
    {
        return $this->hasCurrentTile() && $this->expires_at?->isPast();
    }
}
