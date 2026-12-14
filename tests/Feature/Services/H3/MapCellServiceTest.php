<?php

namespace Tests\Feature\Services\H3;

use App\Jobs\ProcessH3Batch;
use App\Models\MapProcessingBatch;
use App\Services\H3\H3Grid;
use App\Services\H3\MapCellService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class MapCellServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_adjacent_map_requests_keep_new_cells_in_separate_batches(): void
    {
        $centerA = '871fa470effffff';
        $sharedCells = [
            '871fa470efffffe',
            '871fa470efffffd',
            '871fa470efffffc',
            '871fa470efffffb',
            '871fa470efffffa',
            '871fa470efffff9',
        ];
        $newCellsFromRequestB = [
            '871fa470efffff8',
            '871fa470efffff7',
            '871fa470efffff6',
        ];
        $requestACells = [$centerA, ...$sharedCells];
        $requestBCells = [
            $sharedCells[0],
            $centerA,
            $sharedCells[1],
            $sharedCells[2],
            ...$newCellsFromRequestB,
        ];

        $cellDisks = [];
        foreach ($requestACells as $cellId) {
            $cellDisks[$cellId] = [$cellId, $centerA];
        }
        foreach ($newCellsFromRequestB as $index => $cellId) {
            $cellDisks[$cellId] = [$cellId, $sharedCells[$index]];
        }

        $grid = Mockery::mock(H3Grid::class);
        $grid->shouldReceive('cellAt')
            ->once()
            ->with(50.0, 4.0)
            ->andReturn($centerA);
        $grid->shouldReceive('cellAt')
            ->once()
            ->with(50.1, 4.1)
            ->andReturn($sharedCells[0]);
        $grid->shouldReceive('disk')
            ->once()
            ->with($centerA)
            ->andReturn($requestACells);
        $grid->shouldReceive('disk')
            ->once()
            ->with($sharedCells[0])
            ->andReturn($requestBCells);
        $grid->shouldReceive('disks')
            ->zeroOrMoreTimes()
            ->andReturnUsing(fn (array $cellIds): array => array_intersect_key(
                $cellDisks,
                array_fill_keys($cellIds, true),
            ));

        Queue::fake([ProcessH3Batch::class]);

        $service = new MapCellService($grid);
        $service->request(50.0, 4.0);
        $service->request(50.1, 4.1);

        $batches = MapProcessingBatch::query()->orderBy('id')->get();

        $this->assertCount(2, $batches);
        $this->assertSame($requestACells, $batches[0]->cell_ids);
        $this->assertSame($newCellsFromRequestB, $batches[1]->cell_ids);
        $this->assertDatabaseHas('h3_cells', [
            'h3_index' => $newCellsFromRequestB[0],
            'status' => 'queued',
            'map_processing_batch_id' => $batches[1]->id,
        ]);
        Queue::assertPushedTimes(ProcessH3Batch::class, 2);
    }
}
