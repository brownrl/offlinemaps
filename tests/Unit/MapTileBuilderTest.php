<?php

namespace Tests\Unit;

use App\Services\H3\H3Grid;
use App\Services\H3\H3TileEncoder;
use App\Services\H3\MapTileBuilder;
use Mockery;
use PHPUnit\Framework\TestCase;

class MapTileBuilderTest extends TestCase
{
    public function test_overpass_query_selects_supported_ways_and_clips_geometry_to_batch_bounds(): void
    {
        $cellId = 'cell-1';
        $boundary = [
            ['lat' => 50.845, 'lng' => 4.349],
            ['lat' => 50.845, 'lng' => 4.351],
            ['lat' => 50.847, 'lng' => 4.351],
            ['lat' => 50.847, 'lng' => 4.349],
            ['lat' => 50.845, 'lng' => 4.349],
        ];
        $grid = Mockery::mock(H3Grid::class);
        $grid->shouldReceive('boundaries')
            ->once()
            ->with([$cellId])
            ->andReturn([$cellId => $boundary]);

        $builder = new MapTileBuilder($grid, Mockery::mock(H3TileEncoder::class));
        $plan = $builder->queryPlan([$cellId], 50.846, 4.350);
        $box = $plan['bounds']['boxes'][0];

        $this->assertStringContainsString('[out:xml]', $plan['query']);
        $this->assertStringContainsString('way["highway"~"^(', $plan['query']);
        $this->assertStringContainsString('out body geom(', $plan['query']);
        $this->assertStringNotContainsString('make mapclass', $plan['query']);
        $this->assertStringContainsString(
            sprintf(
                'out body geom(%.7f,%.7f,%.7f,%.7f);',
                $plan['bounds']['south'],
                $box['west'],
                $plan['bounds']['north'],
                $box['east'],
            ),
            $plan['query'],
        );
        $this->assertStringNotContainsString('out meta', $plan['query']);
    }

    public function test_build_processes_each_supported_way_into_the_cell_tile(): void
    {
        $cellId = 'cell-1';
        $boundary = [
            ['lat' => 50.845, 'lng' => 4.349],
            ['lat' => 50.845, 'lng' => 4.351],
            ['lat' => 50.847, 'lng' => 4.351],
            ['lat' => 50.847, 'lng' => 4.349],
            ['lat' => 50.845, 'lng' => 4.349],
        ];
        $grid = Mockery::mock(H3Grid::class);
        $grid->shouldReceive('boundaries')
            ->once()
            ->with([$cellId])
            ->andReturn([$cellId => $boundary]);
        $grid->shouldReceive('centers')
            ->once()
            ->with([$cellId])
            ->andReturn([$cellId => ['lat' => 50.846, 'lng' => 4.350]]);

        $encoder = Mockery::mock(H3TileEncoder::class);
        $encoder->shouldReceive('encode')
            ->once()
            ->with($cellId, Mockery::on(fn (array $records): bool => count($records) === 1
                && $records[0]['class_id'] === 3
                && count($records[0]['points']) === 2), ['lat' => 50.846, 'lng' => 4.350])
            ->andReturn('tile-bytes');

        $builder = new MapTileBuilder($grid, $encoder);
        $tiles = $builder->build([$cellId], [
            'elements' => [
                [
                    'highway' => 'residential',
                    'geometry' => [
                        [4.3495, 50.846],
                        [4.3505, 50.846],
                    ],
                ],
            ],
        ], 50.846, 4.350);

        $this->assertSame([$cellId => 'tile-bytes'], $tiles);
    }
}
