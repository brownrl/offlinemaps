<?php

namespace App\Services\H3;

use RuntimeException;

class MapTileBuilder
{
    private const EARTH_RADIUS_METRES = 6_371_008.8;

    private const EDGE_MARGIN_METRES = 100.0;

    private const SIMPLIFY_METRES = 1.5;

    /** @var array<string, int> */
    private const HIGHWAY_CLASSES = [
        'primary' => 0,
        'primary_link' => 0,
        'secondary' => 1,
        'secondary_link' => 1,
        'tertiary' => 2,
        'tertiary_link' => 2,
        'unclassified' => 3,
        'residential' => 3,
        'living_street' => 3,
        'road' => 3,
        'service' => 4,
        'cycleway' => 5,
        'track' => 5,
        'path' => 5,
        'footway' => 5,
        'pedestrian' => 5,
        'bridleway' => 5,
        'steps' => 5,
    ];

    public function __construct(
        private readonly H3Grid $grid,
        private readonly H3TileEncoder $encoder,
    ) {}

    /**
     * @param  array<int, string>  $cellIds
     * @return array{query: string, bounds: array{south: float, north: float, boxes: array<int, array{west: float, east: float}>}}
     */
    public function queryPlan(array $cellIds, float $originLat, float $originLng): array
    {
        $latitudes = [];
        $longitudeDeltas = [];

        foreach ($this->grid->boundaries($cellIds) as $boundary) {
            foreach ($boundary as $point) {
                $latitudes[] = $point['lat'];
                $longitudeDeltas[] = $this->wrapLongitudeDelta($point['lng'] - $originLng);
            }
        }

        if ($latitudes === [] || $longitudeDeltas === []) {
            throw new RuntimeException('Cannot build an Overpass query for an empty cell batch.');
        }

        $latitudePadding = self::EDGE_MARGIN_METRES / 111_320.0;
        $longitudeScale = max(0.01, abs(cos(deg2rad($originLat))));
        $longitudePadding = self::EDGE_MARGIN_METRES / (111_320.0 * $longitudeScale);
        $south = max(-90.0, min($latitudes) - $latitudePadding);
        $north = min(90.0, max($latitudes) + $latitudePadding);
        $west = $originLng + min($longitudeDeltas) - $longitudePadding;
        $east = $originLng + max($longitudeDeltas) + $longitudePadding;

        while ($west < -180.0) {
            $west += 360.0;
            $east += 360.0;
        }

        while ($west >= 180.0) {
            $west -= 360.0;
            $east -= 360.0;
        }

        $boxes = $east <= 180.0
            ? [['west' => $west, 'east' => $east]]
            : [
                ['west' => $west, 'east' => 180.0],
                ['west' => -180.0, 'east' => $east - 360.0],
            ];

        $bounds = [
            'south' => round($south, 7),
            'north' => round($north, 7),
            'boxes' => array_map(fn (array $box): array => [
                'west' => round($box['west'], 7),
                'east' => round($box['east'], 7),
            ], $boxes),
        ];

        $highways = implode('|', array_keys(self::HIGHWAY_CLASSES));
        $filters = [];

        foreach ($bounds['boxes'] as $box) {
            $filters[] = sprintf(
                '  way["highway"~"^(%s)$"](%.7f,%.7f,%.7f,%.7f);',
                $highways,
                $bounds['south'],
                $box['west'],
                $bounds['north'],
                $box['east'],
            );
        }

        return [
            'bounds' => $bounds,
            'query' => "[out:json][timeout:50];\n(\n".implode("\n", $filters)."\n);\nout body geom;\n",
        ];
    }

    /**
     * @param  array<int, string>  $cellIds
     * @param  array{elements: array<int, array<string, mixed>>}  $source
     * @return array<string, string> Cell ID to zlib-compressed H3D1 file bytes.
     */
    public function build(array $cellIds, array $source, float $originLat, float $originLng): array
    {
        $ways = $this->collectWays($source['elements'] ?? []);
        $tiles = [];
        $boundaries = $this->grid->boundaries($cellIds);
        $centers = $this->grid->centers($cellIds);

        foreach ($cellIds as $cellId) {
            $boundary = array_map(
                fn (array $point): array => $this->project($point['lng'], $point['lat'], $originLat, $originLng),
                $boundaries[$cellId],
            );

            if ($this->polygonArea($boundary) < 0) {
                $boundary = array_reverse($boundary);
            }

            $center = $centers[$cellId];
            $cellOrigin = $this->project($center['lng'], $center['lat'], $originLat, $originLng);
            $records = [];

            foreach ($ways as [$classId, $coordinates]) {
                $line = array_map(
                    fn (array $coordinate): array => $this->project($coordinate[0], $coordinate[1], $originLat, $originLng),
                    $coordinates,
                );
                $line = $this->simplify($line, self::SIMPLIFY_METRES);

                foreach ($this->clipPolyline($line, $boundary) as $part) {
                    if (count($part) < 2) {
                        continue;
                    }

                    $records[] = [
                        'class_id' => $classId,
                        'points' => array_map(
                            fn (array $point): array => [$point[0] - $cellOrigin[0], $point[1] - $cellOrigin[1]],
                            $part,
                        ),
                    ];
                }
            }

            $tiles[$cellId] = $this->encoder->encode($cellId, $records);
        }

        return $tiles;
    }

    /** @param array<int, array<string, mixed>> $elements */
    private function collectWays(array $elements): array
    {
        $ways = [];

        foreach ($elements as $element) {
            if (($element['type'] ?? null) !== 'way') {
                continue;
            }

            $classId = self::HIGHWAY_CLASSES[$element['tags']['highway'] ?? ''] ?? null;
            $geometry = $element['geometry'] ?? [];

            if ($classId === null || ! is_array($geometry) || count($geometry) < 2) {
                continue;
            }

            $coordinates = [];

            foreach ($geometry as $point) {
                if (! isset($point['lon'], $point['lat']) || ! is_numeric($point['lon']) || ! is_numeric($point['lat'])) {
                    continue;
                }

                $coordinates[] = [(float) $point['lon'], (float) $point['lat']];
            }

            if (count($coordinates) >= 2) {
                $ways[] = [$classId, $coordinates];
            }
        }

        return $ways;
    }

    /** @return array{float, float} */
    private function project(float $lng, float $lat, float $originLat, float $originLng): array
    {
        $latitude = deg2rad($lat);
        $originLatitude = deg2rad($originLat);
        $longitudeDelta = deg2rad($this->wrapLongitudeDelta($lng - $originLng));
        $cosine = sin($originLatitude) * sin($latitude)
            + cos($originLatitude) * cos($latitude) * cos($longitudeDelta);
        $angularDistance = acos(max(-1.0, min(1.0, $cosine)));
        $sine = sin($angularDistance);
        $scale = abs($sine) < 1.0e-12 ? 1.0 : $angularDistance / $sine;
        $x = self::EARTH_RADIUS_METRES * $scale * cos($latitude) * sin($longitudeDelta);
        $y = self::EARTH_RADIUS_METRES * $scale * (
            cos($originLatitude) * sin($latitude)
            - sin($originLatitude) * cos($latitude) * cos($longitudeDelta)
        );

        return [$x, $y];
    }

    private function wrapLongitudeDelta(float $degrees): float
    {
        return fmod($degrees + 540.0, 360.0) - 180.0;
    }

    /** @param array<int, array{0: float, 1: float}> $polygon */
    private function polygonArea(array $polygon): float
    {
        $area = 0.0;
        $count = count($polygon);

        for ($index = 0; $index < $count; $index++) {
            $next = ($index + 1) % $count;
            $area += ($polygon[$index][0] * $polygon[$next][1])
                - ($polygon[$next][0] * $polygon[$index][1]);
        }

        return $area / 2.0;
    }

    /** @param array<int, array{0: float, 1: float}> $points */
    private function simplify(array $points, float $tolerance): array
    {
        $count = count($points);

        if ($count <= 2) {
            return $points;
        }

        $keep = [0 => true, $count - 1 => true];
        $stack = [[0, $count - 1]];
        $toleranceSquared = $tolerance * $tolerance;

        while ($stack !== []) {
            [$start, $end] = array_pop($stack);
            $maximumDistance = $toleranceSquared;
            $maximumIndex = null;

            for ($index = $start + 1; $index < $end; $index++) {
                $distance = $this->distanceToSegmentSquared($points[$index], $points[$start], $points[$end]);

                if ($distance > $maximumDistance) {
                    $maximumDistance = $distance;
                    $maximumIndex = $index;
                }
            }

            if ($maximumIndex !== null) {
                $keep[$maximumIndex] = true;
                $stack[] = [$start, $maximumIndex];
                $stack[] = [$maximumIndex, $end];
            }
        }

        ksort($keep);

        return array_map(fn (int $index): array => $points[$index], array_keys($keep));
    }

    /** @param array{0: float, 1: float} $point @param array{0: float, 1: float} $start @param array{0: float, 1: float} $end */
    private function distanceToSegmentSquared(array $point, array $start, array $end): float
    {
        $dx = $end[0] - $start[0];
        $dy = $end[1] - $start[1];
        $lengthSquared = ($dx * $dx) + ($dy * $dy);

        if ($lengthSquared === 0.0) {
            return (($point[0] - $start[0]) ** 2) + (($point[1] - $start[1]) ** 2);
        }

        $position = max(0.0, min(1.0, (($point[0] - $start[0]) * $dx + ($point[1] - $start[1]) * $dy) / $lengthSquared));
        $closestX = $start[0] + ($position * $dx);
        $closestY = $start[1] + ($position * $dy);

        return (($point[0] - $closestX) ** 2) + (($point[1] - $closestY) ** 2);
    }

    /** @param array<int, array{0: float, 1: float}> $points @param array<int, array{0: float, 1: float}> $polygon */
    private function clipPolyline(array $points, array $polygon): array
    {
        $parts = [];
        $current = [];

        for ($index = 0, $last = count($points) - 1; $index < $last; $index++) {
            $clipped = $this->clipSegment($points[$index], $points[$index + 1], $polygon);

            if ($clipped === null) {
                if (count($current) >= 2) {
                    $parts[] = $current;
                }

                $current = [];

                continue;
            }

            [$start, $end] = $clipped;

            if ($current === []) {
                $current = [$start, $end];
            } elseif ($this->pointsNear($current[count($current) - 1], $start)) {
                if (! $this->pointsNear($current[count($current) - 1], $end)) {
                    $current[] = $end;
                }
            } else {
                if (count($current) >= 2) {
                    $parts[] = $current;
                }

                $current = [$start, $end];
            }
        }

        if (count($current) >= 2) {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * @param  array{0: float, 1: float}  $start
     * @param  array{0: float, 1: float}  $end
     * @param  array<int, array{0: float, 1: float}>  $polygon
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null
     */
    private function clipSegment(array $start, array $end, array $polygon): ?array
    {
        $dx = $end[0] - $start[0];
        $dy = $end[1] - $start[1];
        $minimum = 0.0;
        $maximum = 1.0;

        for ($index = 0, $count = count($polygon); $index < $count; $index++) {
            $a = $polygon[$index];
            $b = $polygon[($index + 1) % $count];
            $edgeX = $b[0] - $a[0];
            $edgeY = $b[1] - $a[1];
            $constant = ($edgeX * ($start[1] - $a[1])) - ($edgeY * ($start[0] - $a[0]));
            $slope = ($edgeX * $dy) - ($edgeY * $dx);

            if (abs($slope) < 1.0e-12) {
                if ($constant < -1.0e-7) {
                    return null;
                }

                continue;
            }

            $crossing = -$constant / $slope;

            if ($slope > 0) {
                $minimum = max($minimum, $crossing);
            } else {
                $maximum = min($maximum, $crossing);
            }

            if ($minimum - $maximum > 1.0e-12) {
                return null;
            }
        }

        return [
            [$start[0] + ($minimum * $dx), $start[1] + ($minimum * $dy)],
            [$start[0] + ($maximum * $dx), $start[1] + ($maximum * $dy)],
        ];
    }

    /** @param array{0: float, 1: float} $first @param array{0: float, 1: float} $second */
    private function pointsNear(array $first, array $second): bool
    {
        return abs($first[0] - $second[0]) < 0.01 && abs($first[1] - $second[1]) < 0.01;
    }
}
