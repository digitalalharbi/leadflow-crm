<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Messaging\CampaignAudience;
use App\Domain\Messaging\CampaignReport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCompanyContext;
use App\Jobs\RunMessageCampaign;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageCampaignStep;
use App\Models\MessageTemplate;
use App\Services\AuditLogger;
use App\Services\Email\EmailManager;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Bulk email to an audience. Writing one is a manager's job and sending it needs that person's explicit approval. */
class MessageCampaignController extends Controller
{
    public function __construct(private CampaignAudience $audience, private AuditLogger $audit, private CampaignReport $report) {}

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
            'approved_at' => $c->approved_at?->toIso8601String(), 'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'finished_at' => $c->finished_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'steps' => $c->relationLoaded('steps') ? $c->steps->map(fn ($st) => [
                'uuid' => $st->uuid, 'position' => $st->position, 'delay_hours' => $st->delay_hours,
                'template' => $st->template ? ['uuid' => $st->template->uuid, 'name' => $st->template->name] : null,
                'state' => $st->drafted_at === null ? 'waiting' : ($st->follow_up_campaign_id ? 'drafted' : 'skipped'),
            ])->values()->all() : [],
            'delivery' => $delivery + ['pending' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0],
            // The email pipeline records no opens or clicks (no tracking pixel, no tracked links), so these are unknown, never zero.
            'engagement' => ['tracked' => false, 'opened' => null, 'clicked' => null],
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

        $campaigns = MessageCampaign::with('template:id,uuid,name', 'steps.template:id,uuid,name')->latest('id')->limit(50)->get();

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
        $data = $request->validate([
            'audience_count' => ['required', 'integer', 'min:0'],
            // Optional start time: at least two minutes ahead and within a month, otherwise it goes now.
            'starts_at' => ['nullable', 'date', 'after:+2 minutes', 'before:+31 days'],
        ]);
        $startsAt = ! empty($data['starts_at']) ? Carbon::parse($data['starts_at']) : null;

        $size = $this->audience->size((array) $campaign->filters)['count'];

        if ($campaign->status !== 'draft') {
            return ApiResponse::error('This campaign was already decided.', null, 422);
        }

        if ($size === 0 || (int) $data['audience_count'] !== $size) {
            return ApiResponse::error('The audience changed. Review it again before approving.', ['audience_count' => $size], 409);
        }

        // What the person was allowed to see, and the company or project they had chosen, travels with the approval: the
        // queued run has no request, and without it the audience they approved would widen to the whole workspace.
        $company = $request->header(ResolveCompanyContext::HEADER);
        $project = $request->header('X-Project-Id');
        $filters = (array) $campaign->filters;
        $filters[CampaignAudience::SCOPE_KEY] = [
            'company' => is_string($company) && Str::isUuid($company) ? $company : null,
            'project' => is_string($project) && Str::isUuid($project) ? $project : null,
        ];

        MessageCampaign::whereKey($campaign->id)->where('status', 'draft')->update([
            'status' => $startsAt ? 'scheduled' : 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(),
            'scheduled_at' => $startsAt, 'audience_count' => $size, 'filters' => json_encode($filters),
        ]);

        $this->audit->log('message_campaign.approved', $request->user(), $campaign, ['audience_count' => $size, 'scheduled_at' => $startsAt?->toIso8601String()]);
        $startsAt ? RunMessageCampaign::dispatch($campaign->id, $campaign->tenant_id)->delay($startsAt) : RunMessageCampaign::dispatch($campaign->id, $campaign->tenant_id);

        return ApiResponse::success(['campaign' => $this->row($campaign->refresh()->load('template:id,uuid,name'))]);
    }

    public function cancel(Request $request, string $uuid)
    {
        $this->guard($request);
        $campaign = MessageCampaign::where('uuid', $uuid)->firstOrFail();

        // A draft, or an approved campaign that has not started yet; one already sending cannot be recalled.
        $done = MessageCampaign::whereKey($campaign->id)->whereIn('status', ['draft', 'scheduled'])->update(['status' => 'cancelled']);

        if ($done === 1 && $campaign->status === 'scheduled') {
            $this->audit->log('message_campaign.cancelled', $request->user(), $campaign, ['scheduled_at' => $campaign->scheduled_at?->toIso8601String()]);
        }

        return $done === 1 ? ApiResponse::success(['campaign' => $this->row($campaign->refresh()->load('template:id,uuid,name'))])
            : ApiResponse::error('Only a draft or a scheduled campaign can be cancelled.', null, 422);
    }

    /** The campaign's delivery report: steps, failure reasons with whose move it is, and where the people came from. */
    public function report(Request $request, string $uuid)
    {
        $this->guard($request);
        $campaign = MessageCampaign::where('uuid', $uuid)->firstOrFail();
        $ownMail = app(EmailManager::class)->ownsSender();

        return ApiResponse::success(['report' => $this->report->for($campaign, $ownMail)]);
    }

    /**
     * "Resend to the failed": writes a new draft whose audience is the people this campaign could not reach. It sends
     * nothing. It waits for a person to approve the count like any other campaign, so the approval rule is unchanged.
     * Pressing it again returns the draft already waiting.
     */
    public function resendFailed(Request $request, string $uuid)
    {
        $this->guard($request);
        $source = MessageCampaign::with('template:id,uuid,name')->where('uuid', $uuid)->firstOrFail();

        if (! in_array($source->status, ['done', 'failed'], true)) {
            return ApiResponse::error('Only a finished campaign can be sent again.', null, 422);
        }

        $existing = MessageCampaign::where('status', 'draft')->where('filters->resend_failed_of', $source->uuid)->latest('id')->first();

        if ($existing) {
            return ApiResponse::success(['campaign' => $this->row($existing->load('template:id,uuid,name'))]);
        }

        $filters = ['resend_failed_of' => $source->uuid];
        $size = $this->audience->size($filters);

        if ($size['count'] === 0 || $source->message_template_id === null || ! $source->template?->exists) {
            return ApiResponse::error('Nobody who failed can be emailed again.', null, 422);
        }

        $campaign = MessageCampaign::create([
            'name' => Str::limit($source->name, 100, '').' ↻', 'message_template_id' => $source->message_template_id, 'filters' => $filters,
            'status' => 'draft', 'audience_count' => $size['count'], 'created_by' => $request->user()->id,
        ]);
        $this->audit->log('message_campaign.resend_drafted', $request->user(), $campaign, ['source' => $source->uuid, 'audience_count' => $size['count']]);

        return ApiResponse::created(['campaign' => $this->row($campaign->load('template:id,uuid,name'))]);
    }

    /**
     * Sets the follow-up steps of a campaign: after N hours, anyone who has not written back is offered the next
     * template. Saving a step sends nothing. When one falls due it writes a draft campaign, and that draft waits for
     * a person's approval of its audience like any other. Steps already written cannot be changed.
     */
    public function steps(Request $request, string $uuid)
    {
        $this->guard($request);
        $campaign = MessageCampaign::where('uuid', $uuid)->firstOrFail();

        $data = $request->validate([
            'steps' => ['present', 'array', 'max:'.MessageCampaignStep::MAX_STEPS],
            'steps.*.template_uuid' => ['required', 'uuid'],
            'steps.*.delay_hours' => ['required', 'integer', Rule::in([24, 48, 72, 168])],
        ]);

        if (in_array($campaign->status, ['cancelled', 'failed'], true)) {
            return ApiResponse::error('A cancelled or failed campaign has no follow-ups.', null, 422);
        }

        if ($campaign->steps()->whereNotNull('drafted_at')->exists()) {
            return ApiResponse::error('A follow-up was already written for this campaign.', null, 422);
        }

        $templates = [];
        foreach ($data['steps'] as $step) {
            $template = MessageTemplate::where('uuid', $step['template_uuid'])->where('channel', 'email')->active()->first();
            if (! $template) {
                return ApiResponse::error('That email template is no longer available.', null, 422);
            }
            $templates[] = [$template, (int) $step['delay_hours']];
        }

        DB::transaction(function () use ($campaign, $templates) {
            $campaign->steps()->delete();
            foreach ($templates as $i => [$template, $hours]) {
                $campaign->steps()->create(['position' => $i + 1, 'message_template_id' => $template->id, 'delay_hours' => $hours]);
            }
        });
        $this->audit->log('message_campaign.steps_set', $request->user(), $campaign, ['steps' => count($templates)]);

        return ApiResponse::success(['campaign' => $this->row($campaign->refresh()->load('template:id,uuid,name', 'steps.template:id,uuid,name'))]);
    }
}
