<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MapProcessingBatch extends Model
{
    protected $fillable = [
        'status', 'cell_ids', 'cell_count', 'attempt_count', 'bounds', 'query_hash',
        'started_at', 'finished_at', 'processing_time_ms', 'osm_timestamp', 'error_message',
    ];

    protected function casts(): array
    {
        return [
            'cell_ids' => 'array',
            'bounds' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'processing_time_ms' => 'integer',
            'cell_count' => 'integer',
            'attempt_count' => 'integer',
        ];
    }

    public function cells(): HasMany
    {
        return $this->hasMany(H3Cell::class);
    }

    public function overpassCalls(): HasMany
    {
        return $this->hasMany(OverpassCall::class);
    }
}
