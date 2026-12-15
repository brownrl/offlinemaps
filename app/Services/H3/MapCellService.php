<?php

namespace App\Services\H3;

use App\Jobs\ProcessH3Batch;
use App\Models\H3Cell;
use App\Models\MapProcessingBatch;
use Illuminate\Support\Facades\DB;

class MapCellService
{
    public function __construct(private readonly H3Grid $grid) {}

    /** @return array{status: int, retry_after: ?int, payload: array<string, mixed>} */
    public function request(float $latitude, float $longitude): array
    {
        $resolution = (int) config('maps.resolution', 7);
        $requestedId = $this->grid->cellAt($latitude, $longitude);
        $cellIds = array_merge(
            [$requestedId],
            array_values(array_filter(
                $this->grid->disk($requestedId),
                fn (string $cellId): bool => $cellId !== $requestedId,
            )),
        );
        $createdBatchIds = DB::transaction(function () use ($cellIds, $requestedId, $resolution): array {
            $now = now();
            $rows = array_map(fn (string $cellId): array => [
                'h3_index' => $cellId,
                'resolution' => $resolution,
                'status' => 'missing',
                'format_version' => (int) config('maps.format_version', 1),
                'style_version' => (int) config('maps.style_version', 1),
                'created_at' => $now,
                'updated_at' => $now,
            ], $cellIds);

            DB::table('h3_cells')->insertOrIgnore($rows);

            $cells = H3Cell::query()
                ->whereIn('h3_index', $cellIds)
                ->orderBy('h3_index')
                ->lockForUpdate()
                ->get()
                ->keyBy('h3_index');

            $requested = $cells->get($requestedId);
            $requested->forceFill(['last_requested_at' => $now])->save();

            $batchIds = $cells->pluck('map_processing_batch_id')->filter()->unique()->values();
            $activeBatchIds = $batchIds->isEmpty()
                ? collect()
                : MapProcessingBatch::query()
                    ->whereIn('id', $batchIds)
                    ->whereIn('status', ['queued', 'processing'])
                    ->pluck('id');

            $candidates = [];

            foreach ($cellIds as $cellId) {
                $cell = $cells->get($cellId);
                $hasActiveBatch = $cell->map_processing_batch_id !== null
                    && $activeBatchIds->contains($cell->map_processing_batch_id);
                $needsTile = ! $cell->hasCurrentTile();
                $needsRefresh = $cell->expires_at !== null && $cell->expires_at->isPast();
                $canRetry = $cell->retry_after_at === null || $cell->retry_after_at->isPast();

                if (! $hasActiveBatch && ($needsTile || $needsRefresh) && $canRetry) {
                    $candidates[] = $cell;
                }
            }

            $createdBatchIds = [];

            if ($candidates !== []) {
                $batchCellIds = array_map(
                    fn (H3Cell $cell): string => $cell->h3_index,
                    $candidates,
                );
                $batch = MapProcessingBatch::query()->create([
                    'status' => 'queued',
                    'cell_ids' => $batchCellIds,
                    'cell_count' => count($batchCellIds),
                    'attempt_count' => 0,
                ]);

                foreach ($candidates as $cell) {
                    $cell->forceFill([
                        'status' => 'queued',
                        'map_processing_batch_id' => $batch->id,
                        'retry_after_at' => null,
                        'error_message' => null,
                    ])->save();
                }

                $createdBatchIds[] = $batch->id;
            }

            return $createdBatchIds;
        });

        foreach ($createdBatchIds as $batchId) {
            ProcessH3Batch::dispatch($batchId);
        }

        $cells = H3Cell::query()->whereIn('h3_index', $cellIds)->get()->keyBy('h3_index');
        $requested = $cells->get($requestedId);
        $requestedReady = $requested->hasCurrentTile();
        $retryAfter = null;
        $httpStatus = 200;

        if (! $requestedReady) {
            $httpStatus = $requested->status === 'failed' && $requested->retry_after_at?->isFuture()
                ? 503
                : 202;
            $retryAfter = $requested->retry_after_at?->isFuture()
                ? max(1, (int) now()->diffInSeconds($requested->retry_after_at, false))
                : (int) config('maps.retry_after_seconds', 120);
        }

        $payload = [
            'resolution' => $resolution,
            'status' => $requestedReady ? 'ready' : $requested->status,
            'requested_cell' => $this->cellPayload($requested),
            'cells' => array_map(
                fn (string $cellId): array => $this->cellPayload($cells->get($cellId)),
                $cellIds,
            ),
            'retry_after_seconds' => $retryAfter,
            'tile_format' => 'H3D2+zlib',
            'attribution' => '© OpenStreetMap contributors',
        ];

        return [
            'status' => $httpStatus,
            'retry_after' => $retryAfter,
            'payload' => $payload,
        ];
    }

    /** @return array<string, mixed> */
    private function cellPayload(H3Cell $cell): array
    {
        $ready = $cell->hasCurrentTile();

        return [
            'h3_index' => $cell->h3_index,
            'status' => $ready ? 'ready' : $cell->status,
            'ready' => $ready,
            'stale' => $cell->tileIsStale(),
            'tile_url' => $ready ? $cell->tile_url : null,
            'generated_at' => $ready ? $cell->generated_at?->toIso8601String() : null,
            'expires_at' => $ready ? $cell->expires_at?->toIso8601String() : null,
            'size_bytes' => $ready ? $cell->tile_size_bytes : null,
            'sha256' => $ready ? $cell->sha256 : null,
        ];
    }
}
