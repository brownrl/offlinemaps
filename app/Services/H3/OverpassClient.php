<?php

namespace App\Services\H3;

use App\Models\MapProcessingBatch;
use App\Models\OverpassCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class OverpassClient
{
    public function __construct(private readonly OverpassXmlParser $parser) {}

    /** @return array{elements: array<int, array{highway: string, geometry: array<int, array{0: float, 1: float}>}>, osm_timestamp: ?string, response_bytes: int} */
    public function fetch(MapProcessingBatch $batch, string $query): array
    {
        $key = config('maps.overpass.key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OVERPASS_CH_KEY is not configured.');
        }

        $startedAt = now();
        $started = hrtime(true);
        $call = OverpassCall::query()->create([
            'map_processing_batch_id' => $batch->id,
            'status' => 'started',
            'started_at' => $startedAt,
        ]);
        $responsePath = null;

        try {
            $responsePath = tempnam(sys_get_temp_dir(), 'offlinemaps-overpass-');

            if ($responsePath === false) {
                throw new RuntimeException('Could not create a temporary Overpass response file.');
            }

            $response = Http::asForm()
                ->withHeaders([
                    'X-API-Key' => $key,
                    'User-Agent' => config('maps.overpass.user_agent'),
                ])
                ->withOptions(['sink' => $responsePath])
                ->connectTimeout(10)
                ->timeout((int) config('maps.overpass.timeout_seconds', 55))
                ->post(config('maps.overpass.endpoint'), ['data' => $query]);

            $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $httpStatus = $response->status();
            $responseBytes = (int) (filesize($responsePath) ?: 0);

            if (in_array($httpStatus, [429, 503], true)) {
                $retryAfter = $this->retryAfterSeconds($response->header('Retry-After'));
                $call->update([
                    'status' => 'deferred',
                    'http_status' => $httpStatus,
                    'response_bytes' => $responseBytes,
                    'retry_after_seconds' => $retryAfter,
                    'completed_at' => now(),
                    'duration_ms' => $durationMs,
                    'error_message' => "Overpass.ch returned HTTP {$httpStatus}.",
                ]);

                throw new OverpassDeferredException($retryAfter, $httpStatus);
            }

            if (! $response->successful()) {
                $call->update([
                    'status' => 'failed',
                    'http_status' => $httpStatus,
                    'response_bytes' => $responseBytes,
                    'completed_at' => now(),
                    'duration_ms' => $durationMs,
                    'error_message' => "Overpass.ch returned HTTP {$httpStatus}.",
                ]);

                throw new RuntimeException("Overpass.ch returned HTTP {$httpStatus}.");
            }

            $parsed = $this->parser->parse($responsePath);
            $osmTimestamp = $parsed['osm_timestamp'];

            $call->update([
                'status' => 'succeeded',
                'http_status' => $httpStatus,
                'response_bytes' => $responseBytes,
                'completed_at' => now(),
                'duration_ms' => $durationMs,
                'osm_timestamp' => $osmTimestamp,
            ]);

            return [
                'elements' => $parsed['elements'],
                'osm_timestamp' => $osmTimestamp,
                'response_bytes' => $responseBytes,
            ];
        } catch (OverpassDeferredException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($call->status === 'started') {
                $call->update([
                    'status' => 'failed',
                    'completed_at' => now(),
                    'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
                    'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                ]);
            }

            throw $exception;
        } finally {
            if (is_string($responsePath)) {
                @unlink($responsePath);
            }
        }
    }

    private function retryAfterSeconds(?string $header): int
    {
        if ($header === null || trim($header) === '') {
            return 60;
        }

        if (ctype_digit(trim($header))) {
            return max(1, (int) $header);
        }

        try {
            $retryAt = CarbonImmutable::parse($header);

            return max(1, (int) now()->diffInSeconds($retryAt, false));
        } catch (Throwable) {
            return 60;
        }
    }
}
