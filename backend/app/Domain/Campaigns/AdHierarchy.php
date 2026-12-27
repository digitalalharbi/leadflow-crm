<?php

namespace App\Domain\Campaigns;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The chain a lead came down, by the platform's own ids and never by names alone:
 *
 *   account > campaign > ad set > ad > content > form or page > registration
 *
 * Each step is `native` (an id the platform or our own form gave), or it is absent, and absent is said, not zeroed:
 * `unavailable` when that platform never provides the step (`PlatformCapabilities`), `needs_connection` for the account and
 * the content, which only a connected ad account can name, `missing` when the platform could have given it and did not.
 * A registration is one event the source delivered; the same person arriving twice is two registrations and one lead.
 *
 * One SQL expression per step is the only definition of "which campaign (ad set, ad...) is this lead in". The rows count by
 * it and `apply()` filters by it, so a number on a row equals the list it opens (`/leads?hier[level]=id`). Every sub-select
 * carries its own tenant predicate: raw SQL does not inherit the tenant scope of the models.
 */
final class AdHierarchy
{
    public const LEVELS = ['account', 'campaign', 'ad_set', 'ad', 'content', 'form'];

    /** the capability field of `PlatformCapabilities` that decides whether a missing step is the platform's limit */
    private const CAPABILITY = ['campaign' => 'campaign', 'ad_set' => 'adset', 'ad' => 'ad', 'form' => 'form'];

    private const NAME = ['campaign' => 'leads.campaign_name', 'ad_set' => 'leads.adset_name', 'ad' => 'leads.ad_name', 'form' => 'leads.form_name'];

    private static function expr(string $level): string
    {
        $own = fn (string $table, string $ref) => "(select {$table}.external_id from {$table} where {$table}.id = leads.{$ref} and {$table}.tenant_id = leads.tenant_id)";

        return match ($level) {
            'account' => '(select ad_accounts.external_id from campaigns join ad_accounts on ad_accounts.id = campaigns.ad_account_id and ad_accounts.tenant_id = leads.tenant_id where campaigns.id = leads.campaign_ref_id and campaigns.tenant_id = leads.tenant_id)',
            'campaign' => "nullif(coalesce(nullif(leads.campaign_id, ''), ".$own('campaigns', 'campaign_ref_id').'), \'\')',
            'ad_set' => "nullif(coalesce(nullif(leads.adset_id, ''), ".$own('ad_sets', 'ad_set_ref_id').'), \'\')',
            'ad' => "nullif(coalesce(nullif(leads.ad_id, ''), ".$own('ads', 'ad_ref_id').'), \'\')',
            // The creative of the ad when the registry knows it, else the asset id the lead's own payload named.
            'content' => "nullif(coalesce((select creatives.external_id from ads join creatives on creatives.id = ads.creative_id and creatives.tenant_id = leads.tenant_id where ads.id = leads.ad_ref_id and ads.tenant_id = leads.tenant_id), nullif(leads.asset_external_id, '')), '')",
            'form' => "nullif(coalesce(nullif(leads.form_id, ''), (select landing_forms.uuid::text from landing_forms where landing_forms.id = leads.landing_form_id and landing_forms.tenant_id = leads.tenant_id)), '')",
        };
    }

    /**
     * Narrow a lead query to a branch: `source` (a platform family) and any step, each an id or `none` for "the lead has no such step".
     * An unknown step is ignored, never trusted into SQL.
     *
     * @param  Builder<Lead>  $query
     * @param  array<string,mixed>  $hier
     * @return Builder<Lead>
     */
    public static function apply(Builder $query, array $hier): Builder
    {
        if (isset($hier['source']) && is_string($hier['source']) && $hier['source'] !== '') {
            $source = $hier['source'];
            $values = PlatformCapabilities::valuesOf($source) ?: [$source];
            $source === 'unknown'
                ? $query->where(fn ($w) => $w->whereNull('leads.platform')->orWhere('leads.platform', ''))
                : $query->whereIn('leads.platform', $values);
        }

        foreach (self::LEVELS as $level) {
            if (! isset($hier[$level]) || ! is_scalar($hier[$level])) {
                continue;
            }
            $id = (string) $hier[$level];
            $id === 'none'
                ? $query->whereRaw(self::expr($level).' is null')
                : $query->whereRaw(self::expr($level).' = ?', [$id]);
        }

        return $query;
    }

    /**
     * The rows of one step inside a branch: each native id with its lead count (the list's length), registrations and the
     * duplicates among them, and one `none` row for leads with no such step, with the reason.
     *
     * @param  callable():Builder<Lead>  $scoped  a fresh scoped lead query on each call
     * @param  array<string,mixed>  $hier  the branch (source and the steps above)
     * @return list<array<string,mixed>>
     */
    public static function rows(callable $scoped, string $level, array $hier, ?string $dateFrom = null, ?string $dateTo = null, bool $quality = false): array
    {
        abort_unless(in_array($level, self::LEVELS, true), 422);

        $expr = self::expr($level);
        $name = self::NAME[$level] ?? 'null';
        $query = self::apply($scoped(), $hier)->reorder()
            ->when($dateFrom, fn ($q, $d) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $d)))
            ->when($dateTo, fn ($q, $d) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $d)))
            ->leftJoin('lead_source_events as e', fn ($j) => $j->on('e.lead_id', '=', 'leads.id')->on('e.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("{$expr} as ref, max(nullif({$name}, '')) as name, count(distinct leads.id) as leads, count(e.id) as registrations, count(e.id) filter (where e.was_duplicate) as duplicates")
            ->groupByRaw($expr)->toBase()->get();

        // The same funnel rule M5's ad-kpis counts with (LeadFunnel), grouped by the same step, so a step equals the list its link opens.
        $steps = $quality ? self::apply($scoped(), $hier)->reorder()
            ->when($dateFrom, fn ($q, $d) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $d)))
            ->when($dateTo, fn ($q, $d) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $d)))
            ->selectRaw("{$expr} as ref, ".LeadFunnel::aggregateSelect(['contacted', 'qualified', 'visits', 'reservations', 'won', 'lost']).', count(*) filter (where '.LeadFunnel::stages()['opportunity'].') as opportunities')
            ->groupByRaw($expr)->toBase()->get()->keyBy(fn ($r) => (string) ($r->ref ?? '')) : collect();

        $source = (string) ($hier['source'] ?? '');
        $family = $source === '' ? null : (PlatformCapabilities::sourceOf($source) ?? $source);
        $names = self::syncedNames($level, $query->pluck('ref')->filter()->all());

        return $query->map(function ($r) use ($level, $hier, $family, $names, $dateFrom, $dateTo, $quality, $steps) {
            $href = '/leads?'.http_build_query(array_filter(['date_from' => $dateFrom, 'date_to' => $dateTo]) + ['hier' => array_merge($hier, [$level => $r->ref ?? 'none'])]);

            return [
                'level' => $level,
                'id' => $r->ref,
                'name' => $r->name ?? ($r->ref !== null ? ($names[$r->ref] ?? null) : null),
                'state' => $r->ref !== null ? 'native' : self::absence($level, $family),
                'leads' => (int) $r->leads,
                // No event recorded (a typed or imported row) is "no figure", not zero registrations.
                'registrations' => (int) $r->registrations > 0 ? (int) $r->registrations : null,
                'duplicates' => (int) $r->registrations > 0 ? (int) $r->duplicates : null,
                'href' => $href,
            ] + ($quality ? ['quality' => self::stepsOf($steps->get((string) ($r->ref ?? '')))] : []);
        })->sortBy(fn (array $r) => [$r['id'] === null ? 1 : 0, -$r['leads']])->values()->all();
    }

    /** What a source family is, so ad platforms and every other door sit in one list with a mark and never sum reach. */
    private const KIND = [
        'meta' => 'ad', 'tiktok' => 'ad', 'snapchat' => 'ad', 'google_ads' => 'ad', 'linkedin' => 'ad', 'x' => 'ad',
        'landing_page' => 'form', 'google_sheets' => 'sheet', 'webhook' => 'webhook', 'whatsapp' => 'chat',
        'import' => 'import', 'manual' => 'manual', 'other' => 'other', 'unknown' => 'unknown',
    ];

    /**
     * The top of the hierarchy: one row per source family, ad platforms and non-ad doors together, each with its mark
     * (`kind`), the number of leads (the length of the list its `href` opens), registrations and duplicates, and the steps
     * below it that this kind of source can ever give (`levels`; absent is said, not zeroed). Spend and reach are not here:
     * they belong to ad platforms and are never added across them.
     *
     * @param  callable():Builder<Lead>  $scoped
     * @return list<array<string,mixed>>
     */
    public static function sources(callable $scoped, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $raw = $scoped()->reorder()
            ->when($dateFrom, fn ($q, $d) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $d)))
            ->when($dateTo, fn ($q, $d) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $d)))
            ->leftJoin('lead_source_events as e', fn ($j) => $j->on('e.lead_id', '=', 'leads.id')->on('e.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("coalesce(nullif(leads.platform, ''), 'unknown') as platform, count(distinct leads.id) as leads, count(e.id) as registrations, count(e.id) filter (where e.was_duplicate) as duplicates")
            ->groupByRaw("coalesce(nullif(leads.platform, ''), 'unknown')")->toBase()->get();

        $families = [];

        foreach ($raw as $r) {
            $family = PlatformCapabilities::sourceOf($r->platform) ?? $r->platform;
            $f = &$families[$family];
            $f = ($f ?? ['leads' => 0, 'registrations' => 0, 'duplicates' => 0]);
            $f['leads'] += (int) $r->leads;
            $f['registrations'] += (int) $r->registrations;
            $f['duplicates'] += (int) $r->duplicates;
            unset($f);
        }

        $rows = [];

        foreach ($families as $family => $f) {
            $levels = [];
            foreach (self::CAPABILITY as $level => $field) {
                $levels[$level] = PlatformCapabilities::matrix()[$family][$field] ?? null;
            }

            $rows[] = [
                'level' => 'source',
                'id' => $family,
                'kind' => self::KIND[$family] ?? 'other',
                'leads' => $f['leads'],
                'registrations' => $f['registrations'] > 0 ? $f['registrations'] : null,
                'duplicates' => $f['registrations'] > 0 ? $f['duplicates'] : null,
                // yes / partial / no per step, from the capability matrix; null where the source is not in it (a typed or imported row).
                'levels' => $levels,
                'href' => '/leads?'.http_build_query(array_filter(['date_from' => $dateFrom, 'date_to' => $dateTo]) + ['hier' => ['source' => $family]]),
            ];
        }

        usort($rows, fn ($a, $b) => $b['leads'] <=> $a['leads']);

        return $rows;
    }

    /**
     * What one branch of the hierarchy became, step by step: leads, qualified, interested, opportunity, visit, reservation,
     * won (the funnel's own conditions), with the money of the won ones. Every step carries the list it counts (`href`
     * = the branch plus `funnel=<step>`), so a number is the length of its list. Money is absent (null) when the won leads
     * carry no recorded value, never zero; lost is counted apart. It is the funnel of leads that arrived in the period.
     *
     * @param  callable():Builder<Lead>  $scoped
     * @param  array<string,mixed>  $hier
     * @return array<string,mixed>
     */
    public static function path(callable $scoped, array $hier, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $stage = LeadFunnel::stages();
        $row = self::apply($scoped(), $hier)->reorder()
            ->when($dateFrom, fn ($q, $d) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $d)))
            ->when($dateTo, fn ($q, $d) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $d)))
            ->selectRaw("count(*) as leads,
                count(*) filter (where {$stage['qualified']}) as qualified,
                count(*) filter (where {$stage['interested']}) as interested,
                count(*) filter (where {$stage['opportunity']}) as opportunity,
                count(*) filter (where {$stage['visit']}) as visit,
                count(*) filter (where {$stage['reservation']}) as reservation,
                count(*) filter (where {$stage['won']}) as won,
                count(*) filter (where leads.status = 'lost') as lost,
                count(*) filter (where {$stage['won']} and leads.deal_value_minor is not null) as won_priced,
                ".LeadFunnel::wonRevenueSelect())
            ->toBase()->first();

        $base = array_filter(['date_from' => $dateFrom, 'date_to' => $dateTo]) + ['hier' => $hier];
        $href = fn (?string $funnel) => '/leads?'.http_build_query($base + ($funnel ? ['funnel' => $funnel] : []));
        $steps = [];

        foreach (['leads', 'qualified', 'interested', 'opportunity', 'visit', 'reservation', 'won'] as $key) {
            $steps[] = ['key' => $key, 'count' => (int) $row->$key, 'href' => $href($key === 'leads' ? null : $key)];
        }

        $won = (int) $row->won;
        $priced = (int) $row->won_priced;

        return [
            'branch' => $hier,
            'steps' => $steps,
            'lost' => ['count' => (int) $row->lost, 'href' => '/leads?'.http_build_query($base + ['status' => ['lost']])],
            // Recorded deal values of the won leads; absent when none carries a value, and the unpriced ones are counted.
            'revenue' => $won > 0 && $priced === 0 ? null : ((int) $row->leads > 0 ? round(((int) $row->revenue_minor) / 100, 2) : null),
            'won_unpriced' => max(0, $won - $priced),
        ];
    }

    /** The classes of how sure the attribution of a lead is: verified and inferred by evidence, unattributed by a stated reason, none when never computed. */
    public const ATTRIBUTION = ['verified', 'inferred', 'unattributed', 'none'];

    /** Keep the leads whose current attribution is in `$classes` (`none` = no current attribution row). Tenant-bound inside the subquery. */
    public static function applyAttribution(Builder $query, array $classes): Builder
    {
        $classes = array_values(array_intersect(self::ATTRIBUTION, array_map('strval', $classes)));
        if ($classes === []) {
            return $query->whereRaw('1 = 0');
        }
        $has = fn ($q) => $q->selectRaw('1')->from('lead_attributions as la')->whereColumn('la.lead_id', 'leads.id')->whereColumn('la.tenant_id', 'leads.tenant_id')->where('la.is_current', true);
        $real = array_values(array_diff($classes, ['none']));

        return $query->where(function ($w) use ($classes, $real, $has) {
            if ($real !== []) {
                $w->whereExists(fn ($q) => $has($q)->whereIn('la.status', $real));
            }
            if (in_array('none', $classes, true)) {
                $w->orWhereNotExists(fn ($q) => $has($q));
            }
        });
    }

    /**
     * One ad's leads, split by how sure their attribution is. The parts add up to `leads` (the list the ad's number opens),
     * registrations are every arrival and `unique` is the people among them; a figure with nothing behind it is null, never zero.
     *
     * @param  callable():Builder<Lead>  $scoped
     * @param  array<string,mixed>  $hier
     * @return array<string,mixed>
     */
    public static function attribution(callable $scoped, array $hier, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $base = fn () => self::apply($scoped(), $hier)->reorder()
            ->when($dateFrom, fn ($q, $d) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $d)))
            ->when($dateTo, fn ($q, $d) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $d)));
        $href = fn (?string $class) => '/leads?'.http_build_query(array_filter(['date_from' => $dateFrom, 'date_to' => $dateTo]) + ['hier' => $hier] + ($class ? ['attribution' => [$class]] : []));

        $classes = [];
        foreach (self::ATTRIBUTION as $class) {
            $classes[$class] = ['count' => self::applyAttribution($base(), [$class])->count(), 'href' => $href($class)];
        }
        $unique = $base()->count();
        $events = $base()->join('lead_source_events as e', fn ($j) => $j->on('e.lead_id', '=', 'leads.id')->on('e.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw('count(e.id) as registrations, count(e.id) filter (where e.was_duplicate) as duplicates')->toBase()->first();
        $reg = (int) ($events->registrations ?? 0);

        return [
            'unique' => ['count' => $unique, 'href' => $href(null)],
            'registrations' => $reg > 0 ? $reg : null,
            'duplicates' => $reg > 0 ? (int) $events->duplicates : null,
            'classes' => $classes,
        ];
    }

    /** @return array<string,int>|null the funnel steps of one row; null when the row has no leads (a dash, never zeros) */
    private static function stepsOf(?object $r): ?array
    {
        return $r === null ? null : collect(['contacted', 'qualified', 'opportunities', 'visits', 'reservations', 'won', 'lost'])->mapWithKeys(fn ($k) => [$k => (int) $r->{$k}])->all();
    }

    /** Text length of a creative's headline and body together, in characters: the buckets the comparison reads (a creative with no text has no length). */
    public const LENGTH = ['short' => [1, 59], 'medium' => [60, 159], 'long' => [160, 100000]];

    public const TRAITS = ['format', 'cta', 'length'];

    private const TEXT_LEN = "char_length(coalesce(c.headline, '') || coalesce(c.body, ''))";

    /** The SQL (with its bindings) a creative trait asks of the `creatives c` row: one place for the comparison and for the list behind it. @return array{0:string,1:list<mixed>} */
    public static function traitCondition(string $trait, string $value): array
    {
        return match (true) {
            $trait === 'format' => ['c.format = ?', [$value]],
            $trait === 'cta' => ['c.call_to_action = ?', [$value]],
            $trait === 'length' && isset(self::LENGTH[$value]) => [self::TEXT_LEN.' between ? and ?', self::LENGTH[$value]],
            default => ['1 = 0', []],
        };
    }

    /** Keep the leads whose ad's creative has this trait (tenant-bound on both tables). */
    public static function applyTrait(Builder $query, string $trait, string $value): Builder
    {
        [$cond, $bind] = self::traitCondition($trait, $value);

        return $query->whereRaw("exists (select 1 from ads a join creatives c on c.id = a.creative_id and c.tenant_id = leads.tenant_id where a.id = leads.ad_ref_id and a.tenant_id = leads.tenant_id and {$cond})", $bind);
    }

    /** Why a step is absent: the platform never gives it, only a connected account can name it, or it was simply not sent. */
    public static function absence(string $level, ?string $family): string
    {
        if (in_array($level, ['account', 'content'], true)) {
            return 'needs_connection';
        }

        return $family !== null && PlatformCapabilities::can($family, self::CAPABILITY[$level]) === 'no' ? 'unavailable' : 'missing';
    }

    /**
     * One lead's own chain, every step present or said to be absent.
     *
     * @return list<array{level:string,id:?string,name:?string,state:string}>
     */
    public static function chain(Lead $lead): array
    {
        $lead->loadMissing(['campaignRef.account', 'adSetRef', 'adRef.creative']);
        $family = PlatformCapabilities::sourceOf($lead->platform) ?? ($lead->platform ?: null);
        $blank = fn (?string $v) => ($v === null || trim($v) === '') ? null : $v;

        $values = [
            'account' => [$lead->campaignRef?->account?->external_id, $lead->campaignRef?->account?->name],
            'campaign' => [$blank($lead->campaign_id) ?? $lead->campaignRef?->external_id, $blank($lead->campaign_name) ?? $lead->campaignRef?->name],
            'ad_set' => [$blank($lead->adset_id) ?? $lead->adSetRef?->external_id, $blank($lead->adset_name) ?? $lead->adSetRef?->name],
            'ad' => [$blank($lead->ad_id) ?? $lead->adRef?->external_id, $blank($lead->ad_name) ?? $lead->adRef?->name],
            'content' => [$lead->adRef?->creative?->external_id ?? $lead->asset_external_id, $lead->adRef?->creative?->name],
            'form' => [$blank($lead->form_id) ?? $lead->landingForm?->uuid, $blank($lead->form_name) ?? $lead->landingForm?->name],
        ];

        return array_map(fn (string $level) => [
            'level' => $level,
            'id' => $blank($values[$level][0]),
            'name' => $blank($values[$level][1]),
            'state' => $blank($values[$level][0]) !== null ? 'native' : self::absence($level, $family),
        ], self::LEVELS);
    }

    /**
     * What the source delivered, one row per event and never a name, phone or e-mail: the platform's own lead id, when,
     * whether it was a repeat, and the lead it joined.
     *
     * @param  callable():Builder<Lead>  $scoped
     * @param  array<string,mixed>  $hier
     * @return list<array<string,mixed>>
     */
    public static function registrations(callable $scoped, array $hier, int $limit = 100): array
    {
        return self::apply($scoped(), $hier)->reorder()
            ->join('lead_source_events as e', fn ($j) => $j->on('e.lead_id', '=', 'leads.id')->on('e.tenant_id', '=', 'leads.tenant_id'))
            ->orderByDesc('e.received_at')->limit(min(200, max(1, $limit)))
            ->get(['leads.uuid as lead', 'e.provider', 'e.provider_lead_id', 'e.received_at', 'e.was_duplicate'])
            ->map(fn ($r) => [
                'lead' => $r->lead,
                'provider' => $r->provider,
                'platform_lead_id' => $r->provider_lead_id,
                'received_at' => $r->received_at ? Carbon::parse($r->received_at)->toIso8601String() : null,
                'duplicate' => (bool) $r->was_duplicate,
            ])->all();
    }

    /** @param list<string> $ids @return array<string,string> synced names for the steps the leads did not name themselves (tenant scoped by the models) */
    private static function syncedNames(string $level, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return match ($level) {
            'account' => AdAccount::query()->whereIn('external_id', $ids)->pluck('name', 'external_id')->filter()->all(),
            'content' => Creative::query()->whereIn('external_id', $ids)->pluck('name', 'external_id')->filter()->all(),
            'campaign' => Campaign::query()->whereIn('external_id', $ids)->pluck('name', 'external_id')->all(),
            'ad_set' => AdSet::query()->whereIn('external_id', $ids)->pluck('name', 'external_id')->all(),
            'ad' => Ad::query()->whereIn('external_id', $ids)->pluck('name', 'external_id')->all(),
            default => [],
        };
    }
}
