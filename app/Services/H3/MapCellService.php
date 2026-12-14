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
        $cellDisks = $this->grid->disks($cellIds);

        $createdBatchIds = DB::transaction(function () use ($cellIds, $cellDisks, $requestedId, $resolution): array {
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
                $needsTile = ! $cell->hasTile();
                $needsRefresh = $cell->expires_at !== null && $cell->expires_at->isPast();
                $canRetry = $cell->retry_after_at === null || $cell->retry_after_at->isPast();

                if (! $hasActiveBatch && ($needsTile || $needsRefresh) && $canRetry) {
                    $candidates[] = $cell;
                }
            }

            $queuedBatches = MapProcessingBatch::query()
                ->where('status', 'queued')
                ->orderBy('id')
                ->limit(50)
                ->lockForUpdate()
                ->get();
            $createdBatchIds = [];

            foreach ($candidates as $cell) {
                $assigned = false;
                $cellDisk = $cellDisks[$cell->h3_index] ?? [$cell->h3_index];

                foreach ($queuedBatches as $batch) {
                    $batchCellIds = $batch->cell_ids ?? [];

                    if (count($batchCellIds) >= (int) config('maps.batch_size', 13)
                        || array_intersect($batchCellIds, $cellDisk) === []) {
                        continue;
                    }

                    $batchCellIds[] = $cell->h3_index;
                    $batchCellIds = array_values(array_unique($batchCellIds));
                    $batch->forceFill([
                        'cell_ids' => $batchCellIds,
                        'cell_count' => count($batchCellIds),
                    ])->save();
                    $cell->forceFill([
                        'status' => 'queued',
                        'map_processing_batch_id' => $batch->id,
                        'retry_after_at' => null,
                        'error_message' => null,
                    ])->save();
                    $assigned = true;
                    break;
                }

                if ($assigned) {
                    continue;
                }

                $batch = MapProcessingBatch::query()->create([
                    'status' => 'queued',
                    'cell_ids' => [$cell->h3_index],
                    'cell_count' => 1,
                    'attempt_count' => 0,
                ]);
                $queuedBatches->push($batch);
                $createdBatchIds[] = $batch->id;
                $cell->forceFill([
                    'status' => 'queued',
                    'map_processing_batch_id' => $batch->id,
                    'retry_after_at' => null,
                    'error_message' => null,
                ])->save();
            }

            return $createdBatchIds;
        });

        foreach ($createdBatchIds as $batchId) {
            ProcessH3Batch::dispatch($batchId);
        }

        $cells = H3Cell::query()->whereIn('h3_index', $cellIds)->get()->keyBy('h3_index');
        $requested = $cells->get($requestedId);
        $requestedReady = $requested->hasTile();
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
            'tile_format' => 'H3D1+zlib',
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
        return [
            'h3_index' => $cell->h3_index,
            'status' => $cell->hasTile() ? 'ready' : $cell->status,
            'ready' => $cell->hasTile(),
            'stale' => $cell->tileIsStale(),
            'tile_url' => $cell->tile_url,
            'generated_at' => $cell->generated_at?->toIso8601String(),
            'expires_at' => $cell->expires_at?->toIso8601String(),
            'size_bytes' => $cell->tile_size_bytes,
            'sha256' => $cell->sha256,
        ];
    }
}
