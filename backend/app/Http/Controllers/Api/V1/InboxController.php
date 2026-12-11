<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\InboxItemResource;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * Every conversation in one place, newest first, one row per person.
 *
 * Built on the messages that already exist on each lead. A rep sees the conversations of the leads they may see
 * and no others: the same `visibleTo` the lead list uses.
 */
class InboxController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        // Same rule as a lead's own conversation: a window for outsiders is not the conversations.
        abort_if($user->isExternal(), 403, 'Your role does not include this.');

        $latest = LeadMessage::query()->selectRaw('max(id)')->groupBy('lead_id');

        $query = LeadMessage::query()
            ->whereIn('id', $latest)
            ->whereHas('lead', function ($lead) use ($user, $request) {
                $lead->visibleTo($user);

                if (filled($search = trim((string) $request->input('search', '')))) {
                    $lead->where('full_name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }
            })
            ->with('lead:id,uuid,full_name')
            ->latest('id');

        if ($request->boolean('awaiting')) {
            $query->where('direction', 'inbound');
        }

        if (in_array($channel = $request->input('channel'), ['whatsapp', 'email'], true)) {
            $query->where('channel', $channel);
        }

        return ApiResponse::paginated(
            $query->paginate(max(1, min((int) $request->input('per_page', 25), 100))),
            InboxItemResource::class,
        );
    }
}
