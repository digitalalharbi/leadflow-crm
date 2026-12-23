<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Messaging\DeliveryBoard;
use App\Domain\Messaging\FailureReasons;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What became of the messages sent: per channel and per saved message, with the reasons for what failed. */
class MessageDeliveryController extends Controller
{
    public function show(Request $request, DeliveryBoard $board)
    {
        $data = $request->validate([
            'days' => ['nullable', Rule::in([1, 7, 30, 90])],
            'channel' => ['nullable', Rule::in(['whatsapp', 'email'])],
        ]);

        return ApiResponse::success($board->summary((int) ($data['days'] ?? 7), $request->user(), $data['channel'] ?? null));
    }

    /** The leads behind one reason (or behind the opt-outs) on one channel, one tap from the board. */
    public function leads(Request $request, DeliveryBoard $board)
    {
        $data = $request->validate([
            'days' => ['nullable', Rule::in([1, 7, 30, 90])],
            'channel' => ['required', Rule::in(['whatsapp', 'email'])],
            'group' => ['required', Rule::in([...FailureReasons::groups(), 'opt_out'])],
        ]);

        return ApiResponse::success(['leads' => $board->leads((int) ($data['days'] ?? 7), $data['channel'], $data['group'], $request->user())]);
    }
}
