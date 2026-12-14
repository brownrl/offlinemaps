<?php

namespace App\Services\H3;

use RuntimeException;

class OverpassDeferredException extends RuntimeException
{
    public function __construct(
        public readonly int $retryAfterSeconds,
        public readonly int $httpStatus,
    ) {
        parent::__construct("Overpass.ch deferred the request with HTTP {$httpStatus}.");
    }
}
