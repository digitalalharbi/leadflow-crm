<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * Every email that went (or is waiting to go) to a lead, with what became of it.
 *
 * Read through the leads the caller may see, so the workspace and project boundaries are the leads' own.
 */
class EmailMessageController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('create', MessageTemplate::class);

        $data = $request->validate([
            'status' => ['nullable', 'in:pending,sent,delivered,read,failed'],
        ]);

        $base = LeadMessage::query()
            ->where('channel', MessageChannel::Email->value)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereIn('lead_id', Lead::query()->select('leads.id'));

        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status');

        $page = $base
            ->with('lead:id,uuid,full_name,email')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest('id')
            ->paginate(25);

        return ApiResponse::success([
            'messages' => collect($page->items())->map(fn (LeadMessage $m) => [
                'id' => $m->uuid,
                'lead_id' => $m->lead?->uuid,
                'lead_name' => $m->lead?->full_name,
                'to' => $m->lead?->email,
                'subject' => $m->subject,
                'template_name' => $m->template_name,
                'status' => $m->status?->value,
                'failure_reason' => $m->failure_reason,
                'scheduled_for' => $m->scheduled_for?->toIso8601String(),
                'deferred' => $m->status?->value === 'pending' && ($m->context['deferred']['code'] ?? null) !== null ? ['code' => $m->context['deferred']['code'], 'until' => $m->scheduled_for?->toIso8601String()] : null,
                'sent_at' => $m->sent_at?->toIso8601String(),
                'read_at' => $m->read_at?->toIso8601String(),
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all(),
            'counts' => $counts,
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }
}
