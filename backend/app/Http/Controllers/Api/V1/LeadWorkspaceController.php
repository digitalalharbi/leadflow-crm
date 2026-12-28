<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Campaigns\CampaignMetrics;
use App\Domain\Leads\JourneyFeed;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\NextBestAction;
use App\Domain\Leads\WhyNow;
use App\Domain\Tracking\PlatformCapabilities;
use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Task;
use App\Models\TenantSetting;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * One read for the customer's whole picture: where they stand and for how long, what was done, what is
 * coming, why it is late and what to do next and why. Every part comes from a rule that already exists
 * (`stage_entered_at`, the journey feed, `LeadCounters`, `NextBestAction`, `LeadFunnel`), so the numbers
 * here cannot differ from the lists they open. Read only; the lead is found under the tenant scope and
 * the lead policy, so another workspace's id is a 404 and a rep's colleague's lead is a 403.
 */
class LeadWorkspaceController extends Controller
{
    /** Why a lead is late, most serious first; the first rule that holds is the reason. */
    private const DELAY_RULES = [
        'unassigned' => 'بلا مسؤول',
        'uncontacted' => 'ما تم التواصل بعد',
        'overdue' => 'المتابعة متأخرة',
        'no_reply' => 'ما رد على التواصل',
        'stalled' => 'متعثر بلا حركة',
    ];

    public function show(Request $request, string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        $user = $request->user();
        $target = (int) (TenantSetting::query()->value('first_contact_target_minutes') ?? 30);
        $tz = LeadCounters::timezoneFor($user);

        $entered = $lead->stage_entered_at ?? $lead->created_at;
        $held = fn (string $key): bool => LeadCounters::apply(Lead::query()->whereKey($lead->id), $key, $tz, $target, (int) $user->id)->exists();

        $delay = null;
        foreach (self::DELAY_RULES as $key => $label) {
            if ($held($key)) {
                $delay = ['key' => $key, 'label' => $label];
                break;
            }
        }

        $entries = collect(app(JourneyFeed::class)->for($lead));
        $now = now();
        $past = $entries->filter(fn (array $e) => Carbon::parse($e['at'])->lte($now))->take(50)->values();

        $upcoming = collect();
        if ($lead->next_follow_up_at) {
            $upcoming->push(['kind' => 'follow_up', 'at' => $lead->next_follow_up_at, 'title' => 'متابعة', 'late' => $lead->next_follow_up_at->isPast()]);
        }
        Task::where('lead_id', $lead->id)->where('status', 'open')->whereNotNull('due_at')->get()
            ->each(fn (Task $t) => $upcoming->push(['kind' => 'task', 'at' => $t->due_at, 'title' => $t->title, 'late' => $t->due_at->isPast()]));
        Appointment::where('lead_id', $lead->id)->whereIn('status', Appointment::LIVE)->whereNotNull('scheduled_at')->get()
            ->each(fn (Appointment $a) => $upcoming->push(['kind' => 'appointment', 'at' => $a->scheduled_at, 'title' => 'موعد', 'late' => $a->scheduled_at->isPast()]));

        $next = app(NextBestAction::class)->for($lead, $target);
        $isOpportunity = Lead::query()->whereKey($lead->id)->whereRaw(LeadFunnel::stages()['opportunity'])->exists();

        return ApiResponse::success([
            'stage' => [
                'status' => $lead->status->value,
                'entered_at' => $entered,
                'dwell_days' => (int) floor($entered->diffInMinutes(now()) / 1440),
                'stalled' => $held('stalled'),
            ],
            'opportunity' => [
                'is_opportunity' => $isOpportunity,
                'value_minor' => $lead->deal_value_minor,
                'expected_value_minor' => $lead->expected_value_minor,
            ],
            'source' => $this->source($lead, $request),
            'delay' => $delay,
            'signals' => WhyNow::signals($lead),
            'past_actions' => $past,
            'upcoming_actions' => $upcoming->sortBy('at')->values(),
            'next_action' => ['action' => $next['action'], 'urgency' => $next['urgency'], 'reason' => $next['reason']],
        ]);
    }

    /**
     * Where the customer came from, as a chain: the source family, the campaign and the ad the lead is linked to, and what one
     * opportunity cost that campaign over the last 90 days. Null where nothing is recorded; never zero.
     *
     * @return array{family:?string, campaign:?array<string,mixed>, ad:?array<string,mixed>}
     */
    private function source(Lead $lead, Request $request): array
    {
        $campaign = $lead->campaignRef;
        $ad = $lead->ad_ref_id ? Ad::find($lead->ad_ref_id) : null;
        $cost = null;

        if ($campaign) {
            $row = collect((new CampaignMetrics($request->user(), WorkspaceDay::daysAgo(90), now()))->rows(['platform' => $campaign->platform]))
                ->firstWhere('id', $campaign->uuid);
            $cost = $row['cost_per_opportunity'] ?? null;
        }

        return [
            'family' => $lead->platform ? (PlatformCapabilities::sourceOf($lead->platform) ?? $lead->platform) : null,
            'campaign' => $campaign ? ['id' => $campaign->uuid, 'name' => $campaign->name, 'cost_per_opportunity' => $cost] : null,
            'ad' => $ad ? ['id' => $ad->uuid, 'name' => $ad->name] : null,
        ];
    }
}
