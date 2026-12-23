<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Queues\QueueBoard;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;

/** Job failures by class and queue, and queue depth. The platform's own: a workspace never reaches it. */
class QueueHealthController extends Controller
{
    public function show(QueueBoard $board)
    {
        return ApiResponse::success($board->report());
    }
}
