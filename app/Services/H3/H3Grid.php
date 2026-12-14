<?php

namespace App\Services\H3;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class H3Grid
{
    /** @var array<string, array{lat: float, lng: float}> */
    private array $centers = [];

    /** @var array<string, array<int, array{lat: float, lng: float}>> */
    private array $boundaries = [];

    /** @var array<string, array<int, string>> */
    private array $disks = [];

    /** @var array<string, array<int, string>> */
    private array $neighborCells = [];

    public function cellAt(float $latitude, float $longitude): string
    {
        $cell = $this->runBridge([
            'action' => 'cell',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'resolution' => (int) config('maps.resolution', 7),
        ]);

        if (! is_string($cell)) {
            throw new RuntimeException('The H3 bridge returned an invalid cell index.');
        }

        return $cell;
    }

    /** @return array{lat: float, lng: float} */
    public function center(string $cellId): array
    {
        if (! isset($this->centers[$cellId])) {
            $this->centers[$cellId] = $this->centers([$cellId])[$cellId];
        }

        return $this->centers[$cellId];
    }

    /** @param array<int, string> $cellIds @return array<string, array{lat: float, lng: float}> */
    public function centers(array $cellIds): array
    {
        $missing = array_values(array_diff(array_unique($cellIds), array_keys($this->centers)));

        if ($missing !== []) {
            $centers = $this->runBridge(['action' => 'centers', 'cells' => $missing]);

            foreach ($missing as $cellId) {
                $center = $centers[$cellId] ?? null;

                if (! is_array($center) || count($center) !== 2) {
                    throw new RuntimeException("The H3 bridge returned an invalid center for {$cellId}.");
                }

                $this->centers[$cellId] = ['lat' => (float) $center[0], 'lng' => (float) $center[1]];
            }
        }

        return array_intersect_key($this->centers, array_fill_keys($cellIds, true));
    }

    /** @return array<int, string> */
    public function disk(string $cellId): array
    {
        return $this->disks([$cellId])[$cellId];
    }

    /** @param array<int, string> $cellIds @return array<string, array<int, string>> */
    public function disks(array $cellIds): array
    {
        $missing = array_values(array_diff(array_unique($cellIds), array_keys($this->disks)));

        if ($missing !== []) {
            $disks = $this->runBridge(['action' => 'disks', 'cells' => $missing]);

            foreach ($missing as $cellId) {
                $disk = $disks[$cellId] ?? null;

                if (! is_array($disk) || ! in_array($cellId, $disk, true)) {
                    throw new RuntimeException("The H3 bridge returned an invalid disk for {$cellId}.");
                }

                $this->disks[$cellId] = array_values($disk);
                $this->neighborCells[$cellId] = array_values(array_filter(
                    $disk,
                    fn (string $neighbor): bool => $neighbor !== $cellId,
                ));
            }
        }

        return array_intersect_key($this->disks, array_fill_keys($cellIds, true));
    }

    /** @return array<int, string> */
    public function neighbors(string $cellId): array
    {
        $this->disks([$cellId]);

        return $this->neighborCells[$cellId];
    }

    /** @return array<int, array{lat: float, lng: float}> */
    public function boundary(string $cellId): array
    {
        if (! isset($this->boundaries[$cellId])) {
            $this->boundaries[$cellId] = $this->boundaries([$cellId])[$cellId];
        }

        return $this->boundaries[$cellId];
    }

    /** @param array<int, string> $cellIds @return array<string, array<int, array{lat: float, lng: float}>> */
    public function boundaries(array $cellIds): array
    {
        $missing = array_values(array_diff(array_unique($cellIds), array_keys($this->boundaries)));

        if ($missing !== []) {
            $boundaries = $this->runBridge(['action' => 'boundaries', 'cells' => $missing]);

            foreach ($missing as $cellId) {
                $boundary = $boundaries[$cellId] ?? null;

                if (! is_array($boundary) || count($boundary) < 5) {
                    throw new RuntimeException("The H3 bridge returned an invalid boundary for {$cellId}.");
                }

                $this->boundaries[$cellId] = array_map(
                    fn (array $point): array => ['lat' => (float) $point[0], 'lng' => (float) $point[1]],
                    $boundary,
                );
            }
        }

        return array_intersect_key($this->boundaries, array_fill_keys($cellIds, true));
    }

    /** @param array<string, mixed> $payload */
    private function runBridge(array $payload): mixed
    {
        $process = Process::path(base_path())->input(json_encode($payload, JSON_THROW_ON_ERROR))
            ->timeout(10)
            ->run([
                (string) config('maps.node_binary', 'node'),
                base_path('scripts/h3-bridge.bundle.mjs'),
            ]);

        if (! $process->successful()) {
            $error = trim($process->errorOutput());

            throw new RuntimeException('The H3 bridge failed: '.mb_substr($error, 0, 1000));
        }

        return json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);
    }
}
