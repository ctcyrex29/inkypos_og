<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Scheduling\BackgroundTasks;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /internal/run-schedule: runs background tasks that are due. Called every
 * few minutes by an outside pinger (Render's free plan has no cron), with the
 * shared SCHEDULE_TOKEN in X-Schedule-Token. Without a configured token the
 * endpoint does not exist.
 */
class ScheduleController extends Controller
{
    public function __invoke(Request $request, BackgroundTasks $tasks): JsonResponse
    {
        $token = (string) config('inkypos.schedule_token');
        if ($token === '') {
            throw new ApiException('not_found', 'Not found.', 404);
        }
        if (! hash_equals($token, (string) $request->header('X-Schedule-Token'))) {
            throw new ApiException('unauthenticated', 'Wrong or missing schedule token.', 401);
        }

        return ApiResponse::ok(['tasks' => $tasks->runDue()]);
    }
}
