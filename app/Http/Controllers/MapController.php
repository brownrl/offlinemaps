<?php

namespace App\Http\Controllers;

use App\Http\Requests\MapRequest;
use App\Services\H3\MapCellService;
use Illuminate\Http\JsonResponse;

class MapController extends Controller
{
    public function __invoke(MapRequest $request, MapCellService $cells): JsonResponse
    {
        $result = $cells->request(
            (float) $request->validated('lat'),
            (float) $request->validated('lng'),
        );

        $response = response()->json($result['payload'], $result['status']);

        if ($result['retry_after'] !== null) {
            $response->header('Retry-After', (string) $result['retry_after']);
        }

        return $response;
    }
}
