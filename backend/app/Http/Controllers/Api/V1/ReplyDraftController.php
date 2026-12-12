<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Agents\ReplyDrafter;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Throwable;

/** A suggested reply for one lead. Nothing is sent or stored. */
class ReplyDraftController extends Controller
{
    public function show(Request $request, ReplyDrafter $drafter, string $uuid)
    {
        $this->lead($request, $uuid);

        return ApiResponse::success(['available' => $drafter->available()]);
    }

    public function store(Request $request, ReplyDrafter $drafter, string $uuid)
    {
        $lead = $this->lead($request, $uuid);
        $data = $request->validate(['channel' => ['required', 'in:whatsapp,email']]);

        if (! $drafter->available()) {
            return ApiResponse::error('The AI is not set up for this workspace.', null, 422);
        }

        try {
            return ApiResponse::success(['draft' => $drafter->draft($lead, $data['channel'])]);
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::error('A draft could not be written right now. Try again.', null, 422);
        }
    }

    /** Whoever may write to the lead may ask for a draft; an outsider's window never shows conversations. */
    private function lead(Request $request, string $uuid): Lead
    {
        $lead = Lead::query()->visibleTo($request->user())->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        return $lead;
    }
}
