<?php

namespace App\Jobs;

use App\Models\H3Cell;
use App\Models\MapProcessingBatch;
use App\Services\H3\H3Grid;
use App\Services\H3\MapTileBuilder;
use App\Services\H3\OverpassClient;
use App\Services\H3\OverpassDeferredException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessH3Batch implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $timeout = 90;

    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $batchId) {}

    /** @return array<int, WithoutOverlapping> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('overpass-ch'))
                ->expireAfter(180)
                ->releaseAfter(60),
        ];
    }

    public function handle(OverpassClient $overpass, MapTileBuilder $builder, H3Grid $grid): void
    {
        $batch = DB::transaction(function (): ?MapProcessingBatch {
            $batch = MapProcessingBatch::query()->find($this->batchId);
            if ($batch === null) {
                return null;
            }

            $cells = H3Cell::query()->whereIn('h3_index', $batch->cell_ids ?? [])
                ->where('map_processing_batch_id', $this->batchId)
                ->lockForUpdate()->get();
            if ($cells->isEmpty()) {
                return null;
            }

            $batch = MapProcessingBatch::query()->lockForUpdate()->find($this->batchId);

            if ($batch === null || ! in_array($batch->status, ['queued', 'processing'], true)) {
                return null;
            }

            $batch->forceFill([
                'status' => 'processing',
                'attempt_count' => $batch->attempt_count + 1,
                'started_at' => now(),
                'finished_at' => null,
                'error_message' => null,
            ])->save();

            H3Cell::query()
                ->whereIn('h3_index', $cells->pluck('h3_index'))
                ->where('map_processing_batch_id', $batch->id)
                ->update([
                    'status' => 'processing',
                    'processing_started_at' => now(),
                    'updated_at' => now(),
                ]);

            return $batch->fresh();
        });

        if ($batch === null) {
            return;
        }

        $processingStarted = hrtime(true);
        $writtenPaths = [];

        try {
            $cellIds = $batch->cell_ids ?? [];

            if ($cellIds === []) {
                throw new RuntimeException("Map batch {$batch->id} contains no cells.");
            }

            $origin = $grid->center($cellIds[0]);
            $queryPlan = $builder->queryPlan($cellIds, $origin['lat'], $origin['lng']);
            $batch->forceFill([
                'bounds' => $queryPlan['bounds'],
                'query_hash' => hash('sha256', $queryPlan['query']),
            ])->save();

            // OverpassClient removes the temporary source response after parsing it.
            $source = $overpass->fetch($batch, $queryPlan['query']);
            $tileBytesByCell = $builder->build($cellIds, $source, $origin['lat'], $origin['lng']);
            unset($source['elements']);
            $diskName = (string) config('maps.tile_disk', 'public');
            $disk = Storage::disk($diskName);
            $generatedAt = now();
            $version = $generatedAt->format('YmdHisv').'-'.bin2hex(random_bytes(4));
            $preparedCells = [];

            foreach ($tileBytesByCell as $cellId => $bytes) {
                $path = trim((string) config('maps.tile_directory', 'tiles'), '/').'/res'
                    .(int) config('maps.resolution', 7)."/{$cellId}/{$version}.h3d.zlib";

                if (! $disk->put($path, $bytes)) {
                    throw new RuntimeException("Could not store map tile {$cellId} on disk {$diskName}.");
                }

                $writtenPaths[] = $path;
                $url = $disk->url($path);

                if (! is_string($url) || $url === '') {
                    throw new RuntimeException("Storage disk {$diskName} did not return a tile URL.");
                }

                $preparedCells[$cellId] = [
                    'path' => $path,
                    'url' => $url,
                    'size' => strlen($bytes),
                    'sha256' => hash('sha256', $bytes),
                ];
            }

            $durationMs = (int) round((hrtime(true) - $processingStarted) / 1_000_000);
            $oldPaths = DB::transaction(function () use ($batch, $preparedCells, $source, $diskName, $durationMs): ?array {
                $cells = H3Cell::query()->whereIn('h3_index', array_keys($preparedCells))
                    ->where('map_processing_batch_id', $batch->id)
                    ->lockForUpdate()->get()->keyBy('h3_index');
                $lockedBatch = MapProcessingBatch::query()->lockForUpdate()->findOrFail($batch->id);

                if ($lockedBatch->status !== 'processing' || $cells->count() !== count($preparedCells)
                    || array_diff(array_keys($preparedCells), $cells->keys()->all()) !== []) {
                    return null;
                }

                $oldPaths = [];
                $expiresAt = now()->addYears((int) config('maps.freshness_years', 2));

                foreach ($preparedCells as $cellId => $tile) {
                    $cell = $cells->get($cellId);

                    if ($cell->tile_path !== null && $cell->tile_disk === $diskName) {
                        $oldPaths[] = $cell->tile_path;
                    }

                    $cell->forceFill([
                        'status' => 'ready',
                        'map_processing_batch_id' => null,
                        'tile_disk' => $diskName,
                        'tile_path' => $tile['path'],
                        'tile_url' => $tile['url'],
                        'tile_size_bytes' => $tile['size'],
                        'sha256' => $tile['sha256'],
                        'format_version' => (int) config('maps.format_version', 1),
                        'style_version' => (int) config('maps.style_version', 1),
                        'osm_timestamp' => $source['osm_timestamp'],
                        'generated_at' => now(),
                        'expires_at' => $expiresAt,
                        'processing_time_ms' => $durationMs,
                        'processing_started_at' => null,
                        'retry_after_at' => null,
                        'error_message' => null,
                    ])->save();
                }

                $lockedBatch->forceFill([
                    'status' => 'complete',
                    'finished_at' => now(),
                    'processing_time_ms' => $durationMs,
                    'osm_timestamp' => $source['osm_timestamp'],
                    'error_message' => null,
                ])->save();

                return $oldPaths;
            });

            if ($oldPaths === null) {
                foreach ($writtenPaths as $path) {
                    $disk->delete($path);
                }

                return;
            }

            foreach (array_unique($oldPaths) as $oldPath) {
                $disk->delete($oldPath);
            }
        } catch (OverpassDeferredException $exception) {
            $durationMs = (int) round((hrtime(true) - $processingStarted) / 1_000_000);
            $shouldRetry = DB::transaction(function () use ($batch, $exception, $durationMs): bool {
                $cells = H3Cell::query()->whereIn('h3_index', $batch->cell_ids ?? [])
                    ->where('map_processing_batch_id', $batch->id)
                    ->lockForUpdate()->get();
                $lockedBatch = MapProcessingBatch::query()->lockForUpdate()->findOrFail($batch->id);

                if ($lockedBatch->status !== 'processing' || $cells->isEmpty()) {
                    return false;
                }

                MapProcessingBatch::query()->whereKey($batch->id)->update([
                    'status' => 'queued',
                    'processing_time_ms' => $durationMs,
                    'error_message' => $exception->getMessage(),
                    'updated_at' => now(),
                ]);

                foreach ($cells as $cell) {
                    $cell->forceFill([
                        'status' => $cell->hasCurrentTile() ? 'ready' : 'queued',
                        'processing_started_at' => null,
                    ])->save();
                }

                return true;
            });

            if ($shouldRetry) {
                $this->release($exception->retryAfterSeconds);
            }
        } catch (Throwable $exception) {
            foreach ($writtenPaths as $path) {
                Storage::disk((string) config('maps.tile_disk', 'public'))->delete($path);
            }

            $durationMs = (int) round((hrtime(true) - $processingStarted) / 1_000_000);
            MapProcessingBatch::query()->whereKey($batch->id)->where('status', 'processing')->update([
                'processing_time_ms' => $durationMs,
                'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                'updated_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        $batch = MapProcessingBatch::query()->find($this->batchId);

        if ($batch === null) {
            return;
        }

        DB::transaction(function () use ($batch, $exception): void {
            $cells = H3Cell::query()->whereIn('h3_index', $batch->cell_ids ?? [])
                ->where('map_processing_batch_id', $batch->id)
                ->lockForUpdate()->get();
            $lockedBatch = MapProcessingBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($lockedBatch->status === 'cancelled' || $cells->isEmpty()) {
                return;
            }

            MapProcessingBatch::query()->whereKey($batch->id)->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                'updated_at' => now(),
            ]);

            $cells->each(function (H3Cell $cell) use ($exception): void {
                $cell->forceFill([
                    'status' => $cell->hasCurrentTile() ? 'ready' : 'failed',
                    'map_processing_batch_id' => null,
                    'processing_started_at' => null,
                    'retry_after_at' => now()->addHour(),
                    'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                ])->save();
            });
        });
    }
}
