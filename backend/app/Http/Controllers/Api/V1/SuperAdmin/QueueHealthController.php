<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Queues\QueueBoard;
use App\Domain\Queues\QueueRetry;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** Job failures by class and queue, and queue depth. The platform's own: a workspace never reaches it. */
class QueueHealthController extends Controller
{
    public function show(QueueBoard $board)
    {
        return ApiResponse::success($board->report());
    }

    /**
     * Retry one job class's failures. Some jobs send to a customer, so the owner's explicit `confirm` is required (the
     * screen asks first); the action is audited with the class, queue and count, never a payload.
     */
    public function retry(Request $request, QueueRetry $retry, PlatformAudit $audit)
    {
        $data = $request->validate([
            'queue' => ['required', 'string', 'max:100'],
            'job' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_]+$/'],
            'confirm' => ['required', 'accepted'],
        ]);

        $count = $retry->run($data['queue'], $data['job']);
        $audit->log('queue.retry', $request->user(), null, null, ['queue' => $data['queue'], 'job' => $data['job'], 'retried' => $count]);

        return ApiResponse::success(['retried' => $count]);
    }
}
