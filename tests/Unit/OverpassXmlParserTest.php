<?php

namespace Tests\Unit;

use App\Services\H3\OverpassXmlParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OverpassXmlParserTest extends TestCase
{
    public function test_it_extracts_highway_and_way_geometry_incrementally(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'overpass-parser-test-');
        file_put_contents($path, <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <osm version="0.6">
              <meta osm_base="2026-12-14T12:00:00Z"/>
              <way id="123">
                <tag k="highway" v="residential"/>
                <nd ref="1" lat="50.846" lon="4.3495"/>
                <nd ref="2" lat="50.847" lon="4.3505"/>
              </way>
              <node id="456" lat="50.0" lon="4.0"/>
            </osm>
            XML);

        try {
            $parsed = (new OverpassXmlParser)->parse($path);

            $this->assertSame('2026-12-14T12:00:00Z', $parsed['osm_timestamp']);
            $this->assertSame([
                [
                    'highway' => 'residential',
                    'geometry' => [
                        [4.3495, 50.846],
                        [4.3505, 50.847],
                    ],
                ],
            ], $parsed['elements']);
        } finally {
            @unlink($path);
        }
    }

    public function test_it_throws_the_overpass_remark(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'overpass-parser-test-');
        file_put_contents($path, '<osm><remark>runtime error: query timed out</remark></osm>');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('runtime error: query timed out');

            (new OverpassXmlParser)->parse($path);
        } finally {
            @unlink($path);
        }
    }
}
