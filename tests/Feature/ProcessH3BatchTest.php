<?php

namespace Tests\Feature;

use App\Jobs\ProcessH3Batch;
use App\Models\H3Cell;
use App\Models\MapProcessingBatch;
use App\Services\H3\H3Grid;
use App\Services\H3\MapTileBuilder;
use App\Services\H3\OverpassClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ProcessH3BatchTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_reprocessing_overwrites_the_same_cell_file_and_url(): void
    {
        config(['maps.tile_disk' => 'public', 'maps.tile_directory' => 'tiles']);
        $disk = Storage::fake('public');
        $cellId = '871fa470cffffff';
        $path = "tiles/{$cellId}.h3d.zlib";

        $grid = Mockery::mock(H3Grid::class);
        $grid->shouldReceive('center')->twice()->with($cellId)->andReturn(['lat' => 50.0, 'lng' => 4.0]);
        $builder = Mockery::mock(MapTileBuilder::class);
        $builder->shouldReceive('queryPlan')->twice()->andReturn(['query' => 'query', 'bounds' => []]);
        $builder->shouldReceive('build')->twice()->andReturn([$cellId => 'first'], [$cellId => 'second']);
        $overpass = Mockery::mock(OverpassClient::class);
        $overpass->shouldReceive('fetch')->twice()->andReturn(['elements' => [], 'osm_timestamp' => null]);

        foreach (['first', 'second'] as $contents) {
            $batch = MapProcessingBatch::query()->create([
                'status' => 'queued', 'cell_ids' => [$cellId], 'cell_count' => 1,
            ]);
            H3Cell::query()->updateOrCreate(['h3_index' => $cellId], [
                'status' => 'queued', 'map_processing_batch_id' => $batch->id,
            ]);

            (new ProcessH3Batch($batch->id))->handle($overpass, $builder, $grid);

            $cell = H3Cell::query()->findOrFail($cellId);
            $this->assertSame($path, $cell->tile_path);
            $this->assertStringEndsWith('/'.$path, $cell->tile_url);
            $this->assertSame($contents, $disk->get($path));
            $this->assertSame([$path], $disk->allFiles('tiles'));
        }
    }
}
