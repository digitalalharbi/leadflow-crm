<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Integrations\SyncHealthBoard;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\ConversionExport;
use App\Models\Integration;
use App\Models\Lead;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * What is quietly wrong with the data a workspace is paying to collect.
 *
 * Every number here costs money that has already been spent. A lead with an
 * unreachable phone is a click somebody paid for and nobody can call. A lead
 * with no campaign is a click whose source can never be credited, so the
 * campaign that produced it cannot be scaled and the one that wasted the budget
 * cannot be stopped. None of this shows up as an error anywhere — the lead
 * arrives, the list gets longer, and the reports quietly get less true.
 *
 * Each check carries the filter that opens the leads behind it. A dashboard
 * number nobody can act on is a number people learn to scroll past.
 */
class DataQualityController extends Controller
{
    /** A lead nobody has touched for this long has gone cold on its own. */
    private const STALE_DAYS = 14;

    /** @var array<string, array{group:string, fix:array<string,string>}> */
    private const FIX = [
        'unreachable_phones' => ['group' => 'fields', 'fix' => ['kind' => 'leads']],
        'duplicates' => ['group' => 'duplicates', 'fix' => ['kind' => 'repair', 'repair' => 'duplicates']],
        'missing_attribution' => ['group' => 'attribution', 'fix' => ['kind' => 'repair', 'repair' => 'attribution']],
        'unassigned' => ['group' => 'fields', 'fix' => ['kind' => 'leads']],
        'stale' => ['group' => 'fields', 'fix' => ['kind' => 'leads']],
        'missing_campaign' => ['group' => 'attribution', 'fix' => ['kind' => 'repair', 'repair' => 'attribution']],
        'missing_project' => ['group' => 'fields', 'fix' => ['kind' => 'leads']],
        'unmatchable_conversions' => ['group' => 'attribution', 'fix' => ['kind' => 'leads']],
        'sync_failures' => ['group' => 'sync', 'fix' => ['kind' => 'integrations', 'to' => '/integrations']],
        'event_lag' => ['group' => 'lag', 'fix' => ['kind' => 'integrations', 'to' => '/integrations']],
    ];

    public function __invoke(Request $request)
    {
        // The same authority as the reports: these counts span the workspace,
        // and a rep seeing only their own slice would read it as the whole.
        $this->authorize('export', Lead::class);

        $checks = array_values(array_filter([
            $this->unreachablePhones(),
            $this->duplicates(),
            $this->missingAttribution(),
            $this->unassigned(),
            $this->stale(),
            $this->missingCampaign(),
            $this->missingProject(),
            $this->unmatchableConversions(),
            // How the sources are doing is for those who manage them: a rep sees no count of a thing they cannot open.
            ...($this->mayReadSources($request->user()) ? $this->sourceChecks() : []),
        ]));

        return ApiResponse::success([
            'checks' => $checks,
            /*
             * The denominator, because a count on its own is not a finding.
             *
             * Ten leads with no campaign is a quarter of a small workspace and
             * a rounding error in a large one, and the screen was showing the
             * same "10" either way. It is the share that says whether this is
             * worth somebody's afternoon.
             */
            'total_leads' => Lead::count(),
            'total_issues' => array_sum(array_column($checks, 'count')),
            'integrations' => $this->integrationHealth(),
            'checked_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * A phone that normalisation could not make sense of.
     *
     * The ingestion pipeline normalises every number it can; what is left is
     * what no Saudi format could be read out of — a typo, a landline where a
     * mobile was asked for, or a form field somebody wrote their name into.
     */
    private function unreachablePhones(): array
    {
        $count = Lead::query()
            ->whereNull('phone_normalized')
            ->whereNotIn('status', [LeadStatus::Invalid->value])
            ->count();

        return $this->check('unreachable_phones', $count, ['data_issue' => 'unreachable_phones']);
    }

    /**
     * The same person, arriving twice — by email.
     *
     * Not by phone: `leads_tenant_phone_unique` makes a duplicate phone
     * impossible to insert, so a check for one would report zero forever and
     * quietly imply the workspace had been checked for something it had not.
     * Email carries no such constraint, and a buyer who filled two forms with
     * one address under two numbers is a real pair of records somebody has to
     * merge.
     *
     * Counted as every row caught up in a duplicate group, not the surplus:
     * the list behind this number opens all of them, because you cannot merge
     * two records while looking at one. The count and the list have to be the
     * same rows — a number whose list disagrees with it is worse than no
     * number, since somebody will trust one of the two with no way to tell
     * which.
     */
    private function duplicates(): array
    {
        // Two scoped counts rather than one raw query: the global tenant scope
        // applies to Eloquent and not to a hand-built DB::table(), and this
        // number must never include another workspace's rows.
        $involved = Lead::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->whereIn('email', function ($sub) {
                $sub->from('leads')
                    ->select('email')
                    ->whereNull('deleted_at')
                    ->whereNotNull('email')
                    ->groupBy('tenant_id', 'email')
                    ->havingRaw('count(*) > 1');
            })
            ->count();

        return $this->check('duplicates', $involved, ['data_issue' => 'duplicates']);
    }

    /** No platform and no source: the spend behind it can never be credited. */
    private function missingAttribution(): array
    {
        $count = Lead::query()
            ->whereNull('platform')
            ->whereNull('source')
            ->count();

        return $this->check('missing_attribution', $count, ['data_issue' => 'missing_attribution']);
    }

    private function unassigned(): array
    {
        $count = Lead::query()
            ->whereNull('assigned_to')
            ->whereIn('status', LeadStatus::openValues())
            ->count();

        return $this->check('unassigned', $count, ['data_issue' => 'unassigned']);
    }

    /** Open, assigned, and untouched for a fortnight. */
    private function stale(): array
    {
        $cutoff = now()->subDays(self::STALE_DAYS);

        $count = Lead::query()
            ->whereIn('status', LeadStatus::openValues())
            ->where(fn ($q) => $q->whereNull('last_contact_at')->orWhere('last_contact_at', '<', $cutoff))
            ->where('created_at', '<', $cutoff)
            ->count();

        return $this->check('stale', $count, ['data_issue' => 'stale']);
    }

    /**
     * Came from a paid platform but carries no campaign.
     *
     * Narrower than "missing attribution" on purpose: these are the expensive
     * ones. The platform is known, so the money is traceable in the ad account
     * — but not to anything in here, which is where the ROAS report stops being
     * able to tell the truth.
     */
    private function missingCampaign(): array
    {
        $byPlatform = Lead::query()->reorder()
            ->whereNotNull('platform')
            ->whereNull('campaign_name')
            ->whereNull('campaign_id')
            ->selectRaw('platform, count(*) as n')->groupBy('platform')->orderByDesc('n')->limit(8)->pluck('n', 'platform');

        return $this->check('missing_campaign', (int) $byPlatform->sum(), ['data_issue' => 'missing_campaign'], breakdown: $byPlatform->map(fn ($n, $platform) => ['key' => (string) $platform, 'count' => (int) $n])->values()->all());
    }

    /**
     * Open leads that belong to no project: nothing routes them, no project report counts them, and the project's
     * own funnel is missing a customer it paid for.
     */
    private function missingProject(): array
    {
        $count = Lead::query()->whereNull('project_id')->whereIn('status', LeadStatus::openValues())->count();

        return $this->check('missing_project', $count, ['data_issue' => 'missing_project']);
    }

    /**
     * The two source problems that are not about a lead row: a source that is failing, and one that has gone quiet.
     * Read from the sync board the integrations screen already shows, so the two screens cannot disagree.
     *
     * @return list<array<string,mixed>>
     */
    private function sourceChecks(): array
    {
        $sources = collect(app(SyncHealthBoard::class)->build()['sources'])->where('active', true);
        $total = $sources->count();
        $now = CarbonImmutable::now();

        $failing = $sources->filter(fn ($s) => in_array($s['state'], ['failing', 'backoff'], true) || $s['consecutive_failures'] > 0 || $s['unresolved_rows'] > 0)->values();

        // Silent: a pull source that stopped reading, or a push source that used to send and has not for three days.
        $silent = $sources->filter(fn ($s) => $s['state'] === 'late'
            || ($s['mode'] === 'push' && $s['last_event_at'] !== null && CarbonImmutable::parse($s['last_event_at'])->lt($now->subHours(72))))->values();

        $shape = fn ($rows, string $clock) => $rows->take(5)->map(fn ($s) => [
            'key' => $s['id'], 'label' => $s['name'], 'provider' => $s['provider'],
            'minutes' => ($s[$clock] ?? null) ? (int) CarbonImmutable::parse($s[$clock])->diffInMinutes($now) : null,
        ])->all();

        return [
            $this->check('sync_failures', $failing->count(), [], total: $total, breakdown: $shape($failing, 'last_synced_at')),
            $this->check('event_lag', $silent->count(), [], total: $total, breakdown: $shape($silent, 'last_event_at')),
        ];
    }

    /**
     * Sales the ad platform will never learn about.
     *
     * The upload itself would succeed: the platform accepts a conversion with
     * no identifier, matches it to nobody, and reports it as received. So the
     * optimiser carries on believing every click is equally good, and nothing
     * anywhere says otherwise. This is the only place a workspace finds out.
     */
    private function unmatchableConversions(): array
    {
        $count = ConversionExport::query()
            ->where('status', ConversionExport::UNMATCHABLE)
            ->count();

        return $this->check('unmatchable_conversions', $count, ['data_issue' => 'unmatchable_conversions']);
    }

    /**
     * Connections that have stopped working.
     *
     * A broken integration does not announce itself: leads simply stop
     * arriving, and a quiet morning looks exactly like a slow one.
     */
    private function mayReadSources($user): bool
    {
        return ! ($user->isLimited() || $user->isExternal() || ! ($user->isAdmin() || $user->isManager() || Permissions::has($user, 'integrations')));
    }

    private function integrationHealth(): array
    {
        if (! $this->mayReadSources(request()->user())) {
            return [];
        }

        return Integration::query()
            ->get()
            ->map(fn (Integration $integration) => [
                'id' => $integration->uuid,
                'provider' => $integration->provider,
                'name' => $integration->name,
                'status' => $integration->status,
                'healthy' => $integration->status === Integration::CONNECTED,
                'last_synced_at' => $integration->last_synced_at?->toIso8601String(),
                'last_error' => $integration->last_error,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, string>  $filter  what to send the leads list, so the
     *                                         number opens the work behind it
     */
    private function check(string $key, int $count, array $filter, ?int $total = null, array $breakdown = []): array
    {
        return [
            'key' => $key,
            'count' => $count,
            'filter' => $filter,
            'group' => self::FIX[$key]['group'],
            // What the admin does about it, and where: a list of the leads, a repair on this screen, or a source to open.
            'fix' => self::FIX[$key]['fix'],
            // The denominator when it is not the lead count (sources, not leads).
            'total' => $total,
            'breakdown' => $breakdown,
        ];
    }
}
