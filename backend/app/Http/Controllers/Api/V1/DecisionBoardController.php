<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Analytics\DecisionMetrics;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Campaigns\CampaignRevenue;
use App\Domain\Leads\LeadCounters;
use App\Domain\Sales\SalesFilters;
use App\Domain\Sales\SalesIntelligence;
use App\Domain\Tracking\LeadOrigins;
use App\Enums\ActivityType;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\Whatsapp\WhatsappManager;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The decision surfaces: command centre, marketing, sales and quality, team, WhatsApp, data health.
 *
 * Every figure is `DecisionMetrics` (the one definition) over `SalesFilters` (the one filter set), so a card here is the
 * number in a live or saved report and in the Leads list it opens. Inventory (what is on the desk now), the accepted
 * cohort (what the period's leads became) and activity (what people did in the period) are separate keys and never
 * added together. Money is not computed for a person without `spend.view` / `revenue.view`; it is absent from the
 * response, not hidden by the page. Another workspace's project or person is a 404.
 */
class DecisionBoardController extends Controller
{
    public const SURFACES = ['command', 'marketing', 'sales', 'team', 'whatsapp', 'health'];

    /** The inventory rules the command centre offers as action cards; each opens `/leads?view=<key>`. */
    private const INVENTORY = ['awaiting_contact', 'overdue', 'reply_waiting', 'hot_unassigned', 'unassigned', 'needs_human', 'no_reply_48h', 'due_today'];

    public function __invoke(Request $request, string $surface)
    {
        abort_unless(in_array($surface, self::SURFACES, true), 404);
        $user = $request->user();
        abort_unless(Permissions::has($user, 'analytics.view'), 403);
        abort_if($user->isExternal(), 403);

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'project_id' => ['nullable', 'uuid'],
            'platform' => ['nullable', 'array', 'max:12'], 'platform.*' => ['string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'level' => ['nullable', Rule::in(DecisionMetrics::LEVELS)],
        ]);

        if (isset($data['from'], $data['to'])) {
            $from = CarbonImmutable::parse($data['from'], WorkspaceDay::zone())->startOfDay();
            $to = CarbonImmutable::parse($data['to'], WorkspaceDay::zone())->endOfDay();
            abort_if($from->diffInDays($to) > 365, 422, 'A report covers at most a year.');
        } else {
            $to = WorkspaceDay::today()->endOfDay();
            $from = $to->subDays(((int) ($data['days'] ?? 30)) - 1)->startOfDay();
        }

        $project = isset($data['project_id']) ? Project::query()->where('uuid', $data['project_id'])->firstOrFail() : null;
        $platforms = array_values($data['platform'] ?? []);
        $filters = new SalesFilters($from, $to, $project?->id, null, $platforms, null, $user);
        $costs = Permissions::has($user, 'spend.view');
        $earnings = Permissions::has($user, 'revenue.view');
        $tenant = app(TenantContext::class)->get();
        $terms = ['from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to), 'timezone' => LeadCounters::timezoneFor($user), 'currency' => $tenant?->settings?->currency ?? 'SAR', 'project_id' => $project?->uuid, 'platforms' => $platforms];

        $engine = (new CampaignRevenue($user))->build($from, $to, $project?->id, count($platforms) === 1 ? $platforms[0] : null);
        $maps = SalesIntelligence::spendMaps($engine, $platforms);
        $spendBy = $maps['platform'] + $maps['campaign'];
        $mixed = (bool) ($engine['totals']['mixed_currencies'] ?? false);
        $cohort = $filters->cohort();

        $base = DecisionMetrics::summary($cohort, $maps['total'], $mixed, $costs, $earnings, $terms);

        $payload = match ($surface) {
            'command' => $base + $this->command($filters, $cohort, $user, $spendBy, $mixed, $costs, $earnings),
            'marketing' => $base + DecisionMetrics::breakdown($cohort, $data['level'] ?? 'platform', $spendBy, $mixed, $costs, $earnings),
            'sales' => $base + ['funnel' => LeadFunnel::full($cohort), 'loss_reasons' => SalesIntelligence::lossReasons($cohort), 'inventory' => $this->inventory($filters, $user)],
            'team' => $base + $this->team($cohort),
            'whatsapp' => $base + $this->whatsapp($filters),
            'health' => $base + $this->health($filters, $cohort, $user),
        };

        return ApiResponse::success(['surface' => $surface] + $payload);
    }

    /** @return array<string,mixed> */
    private function command(SalesFilters $filters, $cohort, User $user, array $spendBy, bool $mixed, bool $costs, bool $earnings): array
    {
        return [
            'funnel' => LeadFunnel::full($cohort),
            'series' => $this->series($cohort, LeadCounters::timezoneFor($user)),
            'inventory' => $this->inventory($filters, $user),
            'activity' => $this->activity($filters),
            'sources' => DecisionMetrics::breakdown($cohort, 'platform', $spendBy, $mixed, $costs, $earnings, 8)['rows'],
            'origins' => DecisionMetrics::origins($cohort),
            'attribution_problems' => $this->problems($filters),
        ];
    }

    /**
     * What is on the desk now, whenever the lead arrived: not narrowed by the period, only by project, source and what
     * the viewer may see. Each key is a LeadCounters rule and opens the Leads list with the same rule.
     *
     * @return array<string,int>
     */
    private function inventory(SalesFilters $filters, User $user): array
    {
        return LeadCounters::tally($filters->scope(), array_merge(['open'], self::INVENTORY), LeadCounters::timezoneFor($user), LeadCounters::targetFor($user), $user->id);
    }

    /**
     * What people did in the period, whenever the lead arrived: attempts made (and how many leads they reached),
     * first attempts, qualifications and wins dated in the period. Distinct from the cohort, which follows the leads
     * that ARRIVED in it.
     *
     * @return array<string,int>
     */
    private function activity(SalesFilters $filters): array
    {
        $scope = fn () => $filters->scope();
        $attempts = LeadActivity::query()->whereBetween('created_at', [$filters->from, $filters->to])
            ->whereNotNull('user_id')
            ->whereIn('type', [ActivityType::Called->value, ActivityType::NoAnswer->value, ActivityType::Contacted->value, ActivityType::FollowUpOutcomeRecorded->value])
            ->whereIn('lead_id', $scope()->whereRaw(LeadCounters::liveSql())->select('leads.id'));

        return [
            'attempts' => (clone $attempts)->count(),
            'leads_attempted' => (clone $attempts)->distinct()->count('lead_id'),
            'first_contacts' => $scope()->whereRaw(LeadCounters::liveSql())->whereBetween('leads.first_contact_at', [$filters->from, $filters->to])->count(),
            'qualified' => $scope()->whereRaw(LeadCounters::liveSql())->whereBetween('leads.qualified_at', [$filters->from, $filters->to])->count(),
            'won' => $scope()->whereRaw(LeadCounters::liveSql())->where('leads.status', 'won')->whereBetween('leads.won_at', [$filters->from, $filters->to])->count(),
        ];
    }

    /**
     * One row per day of the period, for the trend lines: accepted, attempted, qualified and won on the day the lead
     * arrived, in the workspace's own day. Days with nothing are present with zeros so a line has no hole.
     *
     * @return list<array<string,int|string>>
     */
    private function series($cohort, string $timezone): array
    {
        $rows = (clone $cohort)->reorder()
            ->selectRaw("(leads.created_at at time zone 'UTC' at time zone ?)::date as day, ".DecisionMetrics::select(), [$timezone])
            ->groupByRaw('1')->orderByRaw('1')->get()->keyBy(fn ($r) => (string) $r->day);

        $filters = null;
        $out = [];
        foreach ($rows as $day => $row) {
            $out[] = ['date' => (string) $day] + collect(['accepted', 'eligible', 'attempted', 'reached', 'qualified', 'won'])->mapWithKeys(fn (string $k) => [$k => (int) $row->{$k}])->all();
        }

        return $out;
    }

    /**
     * Paid platforms that send leads with no campaign, worst first: where the attribution gap is and what closes it.
     *
     * @return list<array<string,mixed>>
     */
    private function problems(SalesFilters $filters): array
    {
        $origins = (new LeadOrigins)->build(Carbon::instance($filters->from), Carbon::instance($filters->to), $filters->projectId);

        return collect($origins['platforms'])->filter(fn ($p) => $p['missing'] > 0)
            ->when($filters->platforms !== [], fn ($c) => $c->whereIn('platform', $filters->platforms))
            ->take(5)->map(fn ($p) => ['platform' => $p['platform'], 'leads' => $p['leads'], 'missing' => $p['missing'], 'missing_percent' => $p['missing_percent'], 'action' => $p['action']])->values()->all();
    }

    /**
     * Fair comparison: every person over the same cohort and the same definitions, with the sample each rate stands on.
     * A row under the minimum sample is shown and marked, never ranked. Unassigned leads are their own row.
     *
     * @return array<string,mixed>
     */
    private function team($cohort): array
    {
        $rows = (clone $cohort)->reorder()->selectRaw('leads.assigned_to as owner, '.DecisionMetrics::select())->groupBy('leads.assigned_to')->get();
        $names = User::query()->where('tenant_id', app(TenantContext::class)->id())->whereIn('id', $rows->pluck('owner')->filter()->all())->pluck('name', 'id');
        $built = $rows->map(function ($row) use ($names) {
            $counts = collect(array_keys(DecisionMetrics::countSql()))->mapWithKeys(fn (string $k) => [$k => (int) $row->{$k}])->all();

            return [
                'owner_id' => $row->owner,
                'name' => $row->owner ? ($names[$row->owner] ?? null) : null,
                'unassigned' => $row->owner === null,
                'sample' => $counts['eligible'],
                'low_sample' => $counts['eligible'] < DecisionMetrics::MIN_SAMPLE,
            ] + DecisionMetrics::shape($counts, null, false, false, false);
        })->sortByDesc('sample')->values()->all();

        return ['rows' => $built, 'min_sample' => DecisionMetrics::MIN_SAMPLE];
    }

    /**
     * Link clicks are what the tracking engine saw; inbound messages are what the channel delivered. They are never one
     * number: with the channel not connected the messages are unavailable, never zero.
     *
     * @return array<string,mixed>
     */
    private function whatsapp(SalesFilters $filters): array
    {
        $clicks = TrackingEvent::query()->where('event_type', 'whatsapp_click')->whereBetween('occurred_at', [$filters->from, $filters->to])
            ->when($filters->projectId, fn ($q, $id) => $q->where('project_id', $id));
        $manager = app(WhatsappManager::class);
        $connected = $manager->isLive($manager->integration());

        $inbound = $connected
            ? LeadMessage::query()->where('channel', MessageChannel::Whatsapp->value)->where('direction', MessageDirection::Inbound->value)
                ->whereBetween('created_at', [$filters->from, $filters->to])->whereIn('lead_id', $filters->scope()->select('leads.id'))
            : null;

        return ['whatsapp' => [
            'connected' => $connected,
            'clicks' => (clone $clicks)->count(),
            'visitors' => (clone $clicks)->distinct()->count('visitor_id'),
            'inbound_messages' => $inbound?->count(),
            'inbound_senders' => $inbound?->distinct()->count('lead_id'),
            'unavailable' => $connected ? null : 'not_connected',
        ]];
    }

    /** @return array<string,mixed> */
    private function health(SalesFilters $filters, $cohort, User $user): array
    {
        $live = LeadCounters::liveSql();

        return ['health' => [
            'origins' => DecisionMetrics::origins($cohort),
            'problems' => $this->problems($filters),
            'no_project' => (clone $cohort)->reorder()->whereRaw($live)->whereNull('leads.project_id')->count(),
            'no_owner' => (clone $cohort)->reorder()->whereRaw($live.' and '.LeadCounters::rule('unassigned'))->count(),
            'no_phone' => (clone $cohort)->reorder()->whereRaw($live)->whereNull('leads.phone_normalized')->count(),
        ]];
    }
}
