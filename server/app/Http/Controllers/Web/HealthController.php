<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\HealthService;
use Illuminate\Http\JsonResponse;

/**
 * Public liveness/readiness without internal details.
 */
class HealthController extends Controller
{
    public function live(HealthService $health): JsonResponse
    {
        return new JsonResponse($health->liveness());
    }

    public function ready(HealthService $health): JsonResponse
    {
        $result = $health->readiness();

        return new JsonResponse(['status' => $result['status']], $result['status'] === 'ok' ? 200 : 503);
    }
}
