<?php

namespace App\Http\Controllers;

use App\Models\H3Cell;
use App\Models\MapProcessingBatch;
use App\Models\OverpassCall;
use Illuminate\View\View;

class StatsController extends Controller
{
    public function __invoke(): View
    {
        return view('stats', [
            'canReset' => filled(config('maps.stats_reset_token')),
            'processedCells' => H3Cell::query()->whereNotNull('tile_path')->count(),
            'queuedCells' => H3Cell::query()->where('status', 'queued')->count(),
            'failedCells' => H3Cell::query()->where('status', 'failed')->count(),
            'queueJobsRun' => MapProcessingBatch::query()->sum('attempt_count'),
            'overpassCalls' => OverpassCall::query()->count(),
            'averageProcessingTime' => MapProcessingBatch::query()
                ->whereNotNull('processing_time_ms')
                ->avg('processing_time_ms'),
            'recentBatches' => MapProcessingBatch::query()
                ->withCount('overpassCalls')
                ->latest()
                ->limit(10)
                ->get(),
        ]);
    }
}
