<?php

namespace App\Domain\Tracking;

use App\Domain\Repairs\RepairCentre;
use App\Models\Lead;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Preview, then apply, of re-attributing paid leads from what each one already stored.
 *
 * The preview counts what a run WOULD do and writes nothing: how many leads would gain a campaign (matched), how many would
 * only gain ad / ad set / form details (enriched), how many have no evidence at all (unmatched, they stay unknown) and how many
 * are a repeat delivery of the same provider row in the same project (duplicate, left alone so one row is not credited twice). It also says what
 * that does to the campaign totals the reports read, before and after.
 *
 * Applying goes through the repair centre one lead at a time, so every lead keeps its own undoable record and timeline note, and
 * adds one audit entry for the whole run. It re-reads the rows at the press and refuses a preview that no longer matches
 * (token), and a second run over the same leads finds nothing to do. No campaign is ever chosen for a lead without evidence.
 */
class AttributionRun
{
    /** Leads one preview or one apply covers; a bigger backlog is worked in batches that a weak server carries. */
    public const BATCH = 200;

    public function __construct(private AttributionBackfill $backfill, private RepairCentre $centre, private AuditLogger $audit) {}

    /** @return array<string,mixed> */
    public function preview(?string $platform): array
    {
        return $this->summarise($platform, $this->scan($platform));
    }

    /**
     * @return array<string,mixed>
     */
    public function apply(?string $platform, string $token, User $by): array
    {
        $scan = $this->scan($platform);
        $preview = $this->summarise($platform, $scan);

        if (! hash_equals($preview['token'], $token)) {
            return ['stale' => true] + $preview;
        }

        $keys = collect($scan['rows'])->whereIn('class', ['matched', 'enriched'])->pluck('uuid')->values()->all();
        $applied = 0;
        $skipped = 0;

        foreach (array_chunk($keys, RepairCentre::MAX_APPLY) as $chunk) {
            $result = $this->centre->apply('attribution', $chunk, $by);
            $applied += count($result['applied']);
            $skipped += $result['skipped'];
        }

        Cache::forget('attribution-gaps:'.$by->tenant_id.':all');
        foreach (PlatformCapabilities::PAID as $source) {
            Cache::forget('attribution-gaps:'.$by->tenant_id.':'.$source);
        }

        $after = $this->totals($platform);
        $outcome = [
            'applied' => $applied, 'skipped' => $skipped,
            'counts' => $preview['counts'], 'before' => $preview['effect']['before'], 'expected_after' => $preview['effect']['after'], 'actual_after' => $after,
            'matches_preview' => $after === $preview['effect']['after'],
        ];

        $this->audit->log('attribution.run.applied', $by, null, ['platform' => $platform] + $outcome);

        return ['stale' => false] + $outcome;
    }

    /**
     * Reads the next batch of candidates and classifies each from its own evidence. Writes nothing.
     *
     * @return array{rows:list<array<string,mixed>>,complete:bool}
     */
    private function scan(?string $platform): array
    {
        $leads = $this->backfill->candidates($platform)->orderBy('id')->limit(self::BATCH + 1)->get();
        $complete = $leads->count() <= self::BATCH;
        $leads = $leads->take(self::BATCH);

        // The same provider row delivered twice in one project: the earliest lead is the original, a later one is its repeat.
        // (One person in a different project is a different opportunity, and the same phone in one project cannot exist twice.)
        $firstOf = Lead::query()->reorder()->whereIn('provider_lead_id', $leads->pluck('provider_lead_id')->filter()->unique()->all())
            ->selectRaw('provider, provider_lead_id, coalesce(project_id, 0) as project, min(id) as first_id')->groupBy('provider', 'provider_lead_id', DB::raw('coalesce(project_id, 0)'))->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->provider.'|'.$r->provider_lead_id.'|'.$r->project => (int) $r->first_id]);

        $rows = [];

        foreach ($leads as $lead) {
            $run = $this->backfill->run($lead, false);
            $gainsCampaign = isset($run['filled']['campaign_id']) || isset($run['filled']['campaign_name']);
            $platformValue = $lead->platform instanceof \BackedEnum ? $lead->platform->value : (string) $lead->platform;
            $provider = $lead->provider instanceof \BackedEnum ? $lead->provider->value : (string) $lead->provider;
            $first = filled($lead->provider_lead_id) ? ($firstOf[$provider.'|'.$lead->provider_lead_id.'|'.(int) $lead->project_id] ?? $lead->id) : $lead->id;

            $class = match (true) {
                $first < $lead->id => 'duplicate',
                $gainsCampaign => 'matched',
                $run['filled'] !== [] || $run['linked'] => 'enriched',
                default => 'unmatched',
            };

            $rows[] = [
                'id' => $lead->id, 'uuid' => $lead->uuid, 'class' => $class, 'platform' => $platformValue,
                'before' => $this->label($lead->campaign_name, $lead->campaign_id),
                'after' => $this->label($run['filled']['campaign_name'] ?? $lead->campaign_name, $run['filled']['campaign_id'] ?? $lead->campaign_id),
                'from' => $run['from'],
            ];
        }

        return ['rows' => $rows, 'complete' => $complete];
    }

    /**
     * @param  array{rows:list<array<string,mixed>>,complete:bool}  $scan
     * @return array<string,mixed>
     */
    private function summarise(?string $platform, array $scan): array
    {
        $rows = collect($scan['rows']);
        $counts = ['scanned' => $rows->count()] + array_fill_keys(['matched', 'enriched', 'unmatched', 'duplicate'], 0);

        foreach ($rows as $r) {
            $counts[$r['class']]++;
        }

        $before = $this->totals($platform);
        $named = $this->named($platform);
        $after = $named;
        $rowsToWrite = $rows->whereIn('class', ['matched', 'enriched']);

        foreach ($rowsToWrite as $r) {
            if ($r['before'] === $r['after']) {
                continue;
            }

            $r['before'] === null || $after[$r['before']] = ($after[$r['before']] ?? 0) - 1;
            $r['after'] === null || $after[$r['after']] = ($after[$r['after']] ?? 0) + 1;
        }

        $gained = $rowsToWrite->filter(fn ($r) => $r['before'] === null && $r['after'] !== null)->count();
        $campaigns = collect($after)->map(fn (int $n, string $name) => ['name' => (string) $name, 'before' => $named[$name] ?? 0, 'after' => $n, 'delta' => $n - ($named[$name] ?? 0)])
            ->filter(fn ($c) => $c['delta'] !== 0)->sortByDesc('delta')->take(15)->values()->all();

        return [
            'platform' => $platform,
            'counts' => $counts,
            'complete' => $scan['complete'],
            'effect' => [
                'before' => $before,
                'after' => ['leads' => $before['leads'], 'with_campaign' => $before['with_campaign'] + $gained, 'unknown' => $before['unknown'] - $gained],
                'campaigns' => $campaigns,
            ],
            // Names which leads would be written: a preview that no longer matches the rows is refused at the press.
            'token' => sha1(($platform ?? 'all').'|'.$rowsToWrite->pluck('uuid')->sort()->implode(',')),
        ];
    }

    /**
     * What the reports read today: paid leads, those naming a campaign, those that do not (unknown stays unknown).
     *
     * @return array{leads:int,with_campaign:int,unknown:int}
     */
    private function totals(?string $platform): array
    {
        $row = $this->paid($platform)->selectRaw("count(*) as leads, count(*) filter (where coalesce(nullif(campaign_name,''), nullif(campaign_id,'')) is not null) as named")->toBase()->first();
        $leads = (int) ($row->leads ?? 0);
        $named = (int) ($row->named ?? 0);

        return ['leads' => $leads, 'with_campaign' => $named, 'unknown' => $leads - $named];
    }

    /** @return array<string,int> */
    private function named(?string $platform): array
    {
        return $this->paid($platform)->selectRaw("coalesce(nullif(campaign_name,''), nullif(campaign_id,'')) as label, count(*) as n")
            ->groupBy(DB::raw("coalesce(nullif(campaign_name,''), nullif(campaign_id,''))"))->toBase()->get()
            ->filter(fn ($r) => $r->label !== null)->mapWithKeys(fn ($r) => [(string) $r->label => (int) $r->n])->all();
    }

    private function paid(?string $platform)
    {
        $values = $platform !== null ? PlatformCapabilities::valuesOf($platform) : PlatformCapabilities::paidValues();

        return Lead::query()->reorder()->whereIn('platform', $values);
    }

    private function label(?string $name, ?string $id): ?string
    {
        $v = trim((string) $name) !== '' ? trim((string) $name) : trim((string) $id);

        return $v === '' ? null : $v;
    }
}
