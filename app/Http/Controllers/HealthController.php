<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Readiness probe: 200 only when PostgreSQL and Redis both answer.
 * The failure body never carries exception text, hosts or credentials;
 * the cause goes to the log (class name only) for the operator.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');
            Redis::ping();
        } catch (Throwable $e) {
            Log::warning('health check failed', ['exception' => $e::class]);

            return response()->json([
                'error' => 'A required dependency is unavailable.',
                'code' => 'dependency_unavailable',
            ], 503);
        }

        return response()->json(['status' => 'ok']);
    }
}
