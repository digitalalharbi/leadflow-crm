<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Messaging\CampaignAudience;
use App\Http\Controllers\Controller;
use App\Jobs\RunMessageCampaign;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** Bulk email to an audience. Writing one is a manager's job and sending it needs that person's explicit approval. */
class MessageCampaignController extends Controller
{
    public function __construct(private CampaignAudience $audience, private AuditLogger $audit) {}

    private function guard(Request $request): void
    {
        abort_unless($request->user()->seesAllLeads(), 403);
    }

    private function row(MessageCampaign $c, array $delivery = []): array
    {
        return [
            'uuid' => $c->uuid, 'name' => $c->name, 'status' => $c->status, 'filters' => $c->filters,
            'template' => $c->template ? ['uuid' => $c->template->uuid, 'name' => $c->template->name] : null,
            'audience_count' => $c->audience_count, 'queued_count' => $c->queued_count, 'skipped_count' => $c->skipped_count,
            'approved_at' => $c->approved_at?->toIso8601String(), 'finished_at' => $c->finished_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'delivery' => $delivery + ['pending' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0],
        ];
    }

    private function filters(Request $request): array
    {
        $d = $request->validate([
            'filters' => ['nullable', 'array'],
            'filters.statuses' => ['nullable', 'array', 'max:12'], 'filters.statuses.*' => ['string', 'max:30'],
            'filters.platforms' => ['nullable', 'array', 'max:12'], 'filters.platforms.*' => ['string', 'max:30'],
            'filters.project_uuids' => ['nullable', 'array', 'max:30'], 'filters.project_uuids.*' => ['uuid'],
        ]);

        return (array) ($d['filters'] ?? []);
    }

    public function index(Request $request)
    {
        $this->guard($request);

        $campaigns = MessageCampaign::with('template:id,uuid,name')->latest('id')->limit(50)->get();

        // What became of each campaign's own emails, in one query: the tenant scope applies to it like any other.
        $delivery = [];
        foreach (LeadMessage::query()->whereIn('message_campaign_id', $campaigns->pluck('id'))
            ->toBase()->selectRaw('message_campaign_id, status, count(*) as n')->groupBy('message_campaign_id', 'status')->get() as $r) {
            $delivery[$r->message_campaign_id][$r->status] = (int) $r->n;
        }

        return ApiResponse::success(['campaigns' => $campaigns->map(fn ($c) => $this->row($c, $delivery[$c->id] ?? []))]);
    }

    /** How many people this filter reaches, before anything is saved. */
    public function audience(Request $request)
    {
        $this->guard($request);

        return ApiResponse::success($this->audience->size($this->filters($request)));
    }

    public function store(Request $request)
    {
        $this->guard($request);

        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'template_uuid' => ['required', 'uuid']]);
        $template = MessageTemplate::where('uuid', $data['template_uuid'])->where('channel', 'email')->active()->first();

        if (! $template) {
            return ApiResponse::error('That email template is no longer available.', null, 422);
        }

        $filters = $this->filters($request);
        $size = $this->audience->size($filters);

        $campaign = MessageCampaign::create([
            'name' => $data['name'], 'message_template_id' => $template->id, 'filters' => $filters,
            'status' => 'draft', 'audience_count' => $size['count'], 'created_by' => $request->user()->id,
        ]);

        return ApiResponse::created(['campaign' => $this->row($campaign->load('template:id,uuid,name'))]);
    }

    /** The approval: the person confirms the audience size they saw, and only then does anything go out. */
    public function approve(Request $request, string $uuid)
    {
        $this->guard($request);
        $campaign = MessageCampaign::where('uuid', $uuid)->firstOrFail();
        $data = $request->validate(['audience_count' => ['required', 'integer', 'min:0']]);

        $size = $this->audience->size((array) $campaign->filters)['count'];

        if ($campaign->status !== 'draft') {
            return ApiResponse::error('This campaign was already decided.', null, 422);
        }

        if ($size === 0 || (int) $data['audience_count'] !== $size) {
            return ApiResponse::error('The audience changed. Review it again before approving.', ['audience_count' => $size], 409);
        }

        MessageCampaign::whereKey($campaign->id)->where('status', 'draft')->update([
            'status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'audience_count' => $size,
        ]);

        $this->audit->log('message_campaign.approved', $request->user(), $campaign, ['audience_count' => $size]);
        RunMessageCampaign::dispatch($campaign->id, $campaign->tenant_id);

        return ApiResponse::success(['campaign' => $this->row($campaign->refresh()->load('template:id,uuid,name'))]);
    }

    public function cancel(Request $request, string $uuid)
    {
        $this->guard($request);
        $campaign = MessageCampaign::where('uuid', $uuid)->firstOrFail();

        $done = MessageCampaign::whereKey($campaign->id)->where('status', 'draft')->update(['status' => 'cancelled']);

        return $done === 1 ? ApiResponse::success(['campaign' => $this->row($campaign->refresh()->load('template:id,uuid,name'))])
            : ApiResponse::error('Only a draft can be cancelled.', null, 422);
    }
}
