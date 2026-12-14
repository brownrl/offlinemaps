<?php

namespace Tests\Feature;

use App\Services\H3\MapCellService;
use Mockery;
use Tests\TestCase;

class MapRouteTest extends TestCase
{
    public function test_map_route_accepts_latitude_and_longitude_and_returns_cell_status(): void
    {
        $service = Mockery::mock(MapCellService::class);
        $service->shouldReceive('request')
            ->once()
            ->with(50.9461187, 4.823273)
            ->andReturn([
                'status' => 202,
                'retry_after' => 120,
                'payload' => [
                    'status' => 'queued',
                    'requested_cell' => ['h3_index' => '871fa470effffff'],
                ],
            ]);

        $this->app->instance(MapCellService::class, $service);

        $this->getJson('/map?lat=50.9461187&lng=4.823273')
            ->assertStatus(202)
            ->assertHeader('Retry-After', '120')
            ->assertJsonPath('requested_cell.h3_index', '871fa470effffff');
    }

    public function test_map_route_rejects_missing_or_out_of_range_coordinates(): void
    {
        $service = Mockery::mock(MapCellService::class);
        $service->shouldNotReceive('request');
        $this->app->instance(MapCellService::class, $service);

        $this->getJson('/map?lat=91&lng=4.823273')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lat');

        $this->getJson('/map?lat=50.9461187&lng=-181')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lng');

        $this->getJson('/map')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lat', 'lng']);
    }
}
