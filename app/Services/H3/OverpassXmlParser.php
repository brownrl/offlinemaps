<?php

namespace App\Services\H3;

use RuntimeException;
use XMLReader;

class OverpassXmlParser
{
    /**
     * Read Overpass XML incrementally so the entire response is never expanded in memory.
     *
     * @return array{elements: array<int, array{highway: string, geometry: array<int, array{0: float, 1: float}>}>, osm_timestamp: ?string}
     */
    public function parse(string $responsePath): array
    {
        $previousLibxmlErrorSetting = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            if (! @$reader->open($responsePath, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('Overpass.ch returned an invalid XML response.');
            }

            $rootSeen = false;
            $elements = [];
            $osmTimestamp = null;
            $wayDepth = null;
            $highway = null;
            $excluded = false;
            $geometry = [];
            $remark = null;

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    if ($reader->localName === 'osm' && $reader->depth === 0) {
                        $rootSeen = true;
                    } elseif ($reader->localName === 'meta') {
                        $timestamp = $reader->getAttribute('osm_base');
                        $osmTimestamp = is_string($timestamp) ? $timestamp : $osmTimestamp;
                    } elseif ($reader->localName === 'remark') {
                        $remark = mb_substr($reader->readString(), 0, 1000);
                    } elseif ($reader->localName === 'way') {
                        $wayDepth = $reader->depth;
                        $highway = null;
                        $excluded = false;
                        $geometry = [];
                    } elseif ($reader->localName === 'tag' && $wayDepth !== null
                        && $reader->depth === $wayDepth + 1) {
                        $key = $reader->getAttribute('k');
                        $value = $reader->getAttribute('v');
                        if ($key === 'highway' && is_string($value)) {
                            $highway = $value;
                        } elseif (($key === 'area' && $value === 'yes')
                            || ($key === 'footway' && in_array($value, ['sidewalk', 'crossing', 'traffic_island'], true))) {
                            $excluded = true;
                        }
                    } elseif ($reader->localName === 'nd' && $wayDepth !== null && $reader->depth === $wayDepth + 1) {
                        $lat = $reader->getAttribute('lat');
                        $lng = $reader->getAttribute('lon');

                        if (is_string($lat) && is_numeric($lat) && is_string($lng) && is_numeric($lng)) {
                            $geometry[] = [(float) $lng, (float) $lat];
                        }
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->localName === 'way' && $wayDepth === $reader->depth) {
                        if (! $excluded && $highway !== null && count($geometry) >= 2) {
                            $elements[] = [
                                'highway' => $highway,
                                'geometry' => $geometry,
                            ];
                        }

                        $wayDepth = null;
                        $highway = null;
                        $excluded = false;
                        $geometry = [];
                    }
                }
            }

            if (! $rootSeen) {
                throw new RuntimeException('Overpass.ch returned an invalid XML response.');
            }

            if (libxml_get_errors() !== []) {
                throw new RuntimeException('Overpass.ch returned malformed XML.');
            }

            if ($remark !== null) {
                throw new RuntimeException($remark);
            }

            return [
                'elements' => $elements,
                'osm_timestamp' => $osmTimestamp,
            ];
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibxmlErrorSetting);
        }
    }
}
