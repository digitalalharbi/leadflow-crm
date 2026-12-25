<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Communications\CentreBoard;
use App\Domain\Communications\ChannelFunnel;
use App\Domain\Communications\ChannelStatus;
use App\Domain\Communications\ContactTimeline;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadActivityResource;
use App\Http\Resources\LeadMessageResource;
use App\Http\Resources\LeadNoteResource;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The communication centre: one timeline per person across WhatsApp, email and the team's notes, and where each
 * channel stands. It adds no way to send; sending stays with the message and email endpoints and their rules.
 */
class CommunicationsController extends Controller
{
    public function __construct(private ContactTimeline $timeline, private ChannelStatus $channels, private CentreBoard $centre, private ChannelFunnel $funnel) {}

    public function timeline(Request $request, string $uuid)
    {
        $lead = Lead::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);
        // The same door as the conversation itself: a window for outsiders is not the conversations.
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(ContactTimeline::KINDS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $kind = $data['kind'] ?? 'all';
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 30);

        [$rows, $counts] = $this->timeline->page($lead, $kind, $page, $perPage);

        return ApiResponse::success([
            'items' => $rows->map(fn (array $r) => $r['type'] === 'message'
                ? ['type' => 'message', 'at' => $r['at']?->toIso8601String(), 'message' => (new LeadMessageResource($r['row']))->resolve($request)]
                : ($r['type'] === 'action'
                    ? ['type' => 'action', 'at' => $r['at']?->toIso8601String(), 'activity' => (new LeadActivityResource($r['row']))->resolve($request)]
                    : ['type' => 'note', 'at' => $r['at']?->toIso8601String(), 'note' => (new LeadNoteResource($r['row']))->resolve($request)]))->all(),
            'counts' => $counts,
            'kind' => $kind,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $counts[$kind], 'has_more' => $page * $perPage < $counts[$kind]],
        ]);
    }

    /** Where WhatsApp and email stand for this workspace, what each can do, and the rules every send meets. */
    public function channels(Request $request)
    {
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        return ApiResponse::success($this->channels->report($request->user()));
    }

    /** What the communications centre asks of this person: decision cards, each the length of the list it opens. */
    public function centre(Request $request)
    {
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        return ApiResponse::success($this->centre->report($request->user()));
    }

    /** What became of one channel's messages in the last weeks; the same visibility as the lists it summarises. */
    public function funnel(Request $request)
    {
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');
        $data = $request->validate([
            'channel' => ['required', Rule::in(ChannelFunnel::CHANNELS)],
            'days' => ['sometimes', 'integer', 'in:7,30,90'],
        ]);

        return ApiResponse::success($this->funnel->report($request->user(), $data['channel'], (int) ($data['days'] ?? 30)));
    }
}
