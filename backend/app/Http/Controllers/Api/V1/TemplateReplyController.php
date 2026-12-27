<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Messaging\ReplyDrafts;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class TemplateReplyController extends Controller
{
    /** A reply from the workspace's saved messages, filed as a recommendation that waits for approval. It sends nothing. */
    public function store(Request $request, string $uuid, ReplyDrafts $drafts)
    {
        $lead = Lead::query()->visibleTo($request->user())->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        return ApiResponse::success($drafts->draft($lead, $request->user()));
    }
}
