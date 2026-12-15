<?php

namespace Tests\Feature;

use App\Services\H3\H3TileEncoder;
use Tests\TestCase;

class H3TileEncoderTest extends TestCase
{
    public function test_tile_includes_the_cell_center_and_local_road_coordinates(): void
    {
        $bytes = (new H3TileEncoder)->encode('871fa470effffff', [
            ['class_id' => 3, 'points' => [[-10, 20], [5, 15]]],
        ], ['lat' => 50.9500781, 'lng' => -4.8376191]);

        $tile = gzuncompress($bytes);

        $this->assertSame('H3D2', substr($tile, 0, 4));
        $this->assertSame(7, ord($tile[4]));
        $this->assertSame(['lat' => 509500781, 'lng' => -48376191], unpack('ilat/ilng', substr($tile, 13, 8)));
        $this->assertSame(1, unpack('vcount', substr($tile, 21, 2))['count']);
        $this->assertSame(3, ord($tile[23]));
        $this->assertSame(['x' => 65526, 'y' => 20, 'dx' => 15, 'dy' => 65531],
            unpack('vx/vy/vdx/vdy', substr($tile, 26, 8)));
    }
}
