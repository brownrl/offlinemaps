<?php

namespace App\Services\H3;

use RuntimeException;

class H3TileEncoder
{
    /**
     * @param  array<int, array{class_id: int, points: array<int, array{0: float, 1: float}>}>  $records
     * @param  array{lat: float, lng: float}  $center
     */
    public function encode(string $cellId, array $records, array $center): string
    {
        if (count($records) > 65_535) {
            throw new RuntimeException("Tile {$cellId} has too many segments for H3D2.");
        }

        $cell = hexdec($cellId);
        $payload = 'H3D2'.pack('C', (int) config('maps.resolution', 7));
        $payload .= pack('P', $cell);
        $payload .= pack('V2', (int) round($center['lat'] * 10_000_000), (int) round($center['lng'] * 10_000_000));
        $payload .= pack('v', count($records));

        foreach ($records as $record) {
            $points = $record['points'];

            if (count($points) > 65_535) {
                throw new RuntimeException("A segment in tile {$cellId} has too many points for H3D2.");
            }

            $payload .= pack('Cv', $record['class_id'], count($points));
            $previousX = 0;
            $previousY = 0;

            foreach ($points as [$x, $y]) {
                $localX = (int) round($x);
                $localY = (int) round($y);
                $deltaX = $localX - $previousX;
                $deltaY = $localY - $previousY;

                if ($deltaX < -32_768 || $deltaX > 32_767 || $deltaY < -32_768 || $deltaY > 32_767) {
                    throw new RuntimeException("A coordinate delta does not fit int16 for tile {$cellId}.");
                }

                $payload .= pack('v2', $deltaX & 0xFFFF, $deltaY & 0xFFFF);
                $previousX = $localX;
                $previousY = $localY;
            }
        }

        $compressed = gzcompress($payload, 9);

        if ($compressed === false) {
            throw new RuntimeException("Could not compress H3D2 tile {$cellId}.");
        }

        return $compressed;
    }
}
