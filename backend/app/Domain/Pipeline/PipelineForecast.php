<?php

namespace App\Domain\Pipeline;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Automation\Thresholds;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\PipelineOverview;
use App\Enums\LeadStatus;
use App\Models\TenantSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The pipeline as revenue: per open stage, what is in it, what it is worth, how likely it is to
 * close and how many of its leads have gone quiet.
 *
 * Takes a lead query that already carries the caller's filters, visibility and tenant scope, the
 * same contract as PipelineOverview, so a rep forecasts the leads they may see and no query here
 * can reach another workspace.
 *
 * NOTHING IS INVENTED
 *   value        the sum of the expected values people ENTERED. A stage where nobody entered one is
 *                null (a dash), never zero, and never the project's starting price.
 *   probability  the workspace's own number for the stage; otherwise what this workspace's history
 *                says (leads that reached the stage and then won, over leads that reached it), and
 *                only once there are enough of them (MIN_SAMPLE) and at least one win. Otherwise null.
 *   weighted     value × probability, only where both exist.
 *
 * `count` is the number of leads in the stage and `stalled` the number of them that
 * LeadCounters calls stalled, so each equals the list the board opens
 * (`/leads?status[]=x` and `/leads?status[]=x&stalled=1`).
 */
final class PipelineForecast
{
    /** Fewer leads than this reaching a stage say nothing reliable about what happens next. */
    public const MIN_SAMPLE = 10;

    /** How many stalled leads a stage lists for one-tap nudging. */
    public const STALLED_SHOWN = 5;

    /** The stages money waits in: every board column before the two ends. */
    public const STAGES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'];

    /** Funnel key per stage, for the history-derived probability. */
    private const FUNNEL_KEY = ['new' => 'leads', 'contacted' => 'contacted', 'replied' => 'replied', 'qualified' => 'qualified', 'appointment' => 'appointment', 'negotiation' => 'negotiation'];

    public function __construct(private Builder $leads, private ?TenantSetting $settings = null) {}

    /** The workspace's own probabilities, validated down to known stages and 0 to 100. @return array<string,float> */
    public static function configured(?TenantSetting $settings): array
    {
        $raw = is_array($settings?->stage_probabilities) ? $settings->stage_probabilities : [];
        $out = [];

        foreach (self::STAGES as $stage) {
            $value = $raw[$stage] ?? null;

            if (is_numeric($value) && $value >= 0 && $value <= 100) {
                $out[$stage] = round((float) $value, 1);
            }
        }

        return $out;
    }

    public function build(): array
    {
        $rows = $this->base()
            ->whereIn('leads.status', self::STAGES)
            ->select('leads.status')
            ->selectRaw(sprintf(
                'count(*) as total,
                 count(leads.expected_value_minor) as valued,
                 sum(leads.expected_value_minor) as value_minor,
                 avg(extract(epoch from (now() - coalesce(leads.stage_entered_at, leads.created_at)))) / 86400 as avg_age_days,
                 count(*) filter (where %s) as stalled',
                PipelineOverview::stalledSql(),
            ))
            ->groupBy('leads.status')
            ->get()
            ->keyBy(fn ($row) => $row->status instanceof LeadStatus ? $row->status->value : (string) $row->status);

        $own = self::configured($this->settings);
        $history = $this->history($own);
        $stalledLeads = $this->stalledLeads();

        $stages = [];
        $value = 0;
        $weighted = 0.0;
        $valuedStages = 0;
        $weightedStages = 0;

        foreach (self::STAGES as $stage) {
            $row = $rows->get($stage);
            $valued = (int) ($row->valued ?? 0);
            $valueMinor = $valued > 0 ? (int) $row->value_minor : null;

            [$probability, $source] = array_key_exists($stage, $own)
                ? [$own[$stage], 'workspace']
                : ($history[$stage] ?? null ? [$history[$stage], 'history'] : [null, null]);

            $weightedMinor = $valueMinor !== null && $probability !== null ? $valueMinor * $probability / 100 : null;

            if ($valueMinor !== null) {
                $value += $valueMinor;
                $valuedStages++;
            }

            if ($weightedMinor !== null) {
                $weighted += $weightedMinor;
                $weightedStages++;
            }

            $stages[] = [
                'status' => $stage,
                'count' => (int) ($row->total ?? 0),
                'valued' => $valued,
                'stage_value' => $valueMinor === null ? null : round($valueMinor / 100, 2),
                'probability' => $probability,
                'probability_source' => $source,
                'weighted_value' => $weightedMinor === null ? null : round($weightedMinor / 100, 2),
                'avg_age_days' => $row ? round((float) $row->avg_age_days, 1) : null,
                'stalled' => (int) ($row->stalled ?? 0),
                'stalled_leads' => $stalledLeads[$stage] ?? [],
            ];
        }

        return [
            'stages' => $stages,
            'totals' => [
                'count' => array_sum(array_column($stages, 'count')),
                'valued' => array_sum(array_column($stages, 'valued')),
                'pipeline_value' => $valuedStages > 0 ? round($value / 100, 2) : null,
                'weighted_value' => $weightedStages > 0 ? round($weighted / 100, 2) : null,
                // True when every stage that holds value also has a probability: otherwise the weighted total is partial.
                'weighted_complete' => $valuedStages > 0 && $valuedStages === $weightedStages,
                'stalled' => array_sum(array_column($stages, 'stalled')),
            ],
            'stalled_after_days' => Thresholds::workspace('stalled_after_days'),
            'min_sample' => self::MIN_SAMPLE,
        ];
    }

    /**
     * The chance a lead that reached each stage ends up won, from this workspace's own leads.
     * A stage with fewer than MIN_SAMPLE leads behind it, or a workspace with no win yet, has none.
     *
     * @param  array<string,float>  $skip  stages the workspace has already set; not worked out
     * @return array<string,float|null>
     */
    private function history(array $skip): array
    {
        if (count($skip) === count(self::STAGES)) {
            return [];
        }

        $reached = LeadFunnel::full($this->base());
        $won = (int) ($reached['won'] ?? 0);
        $out = [];

        foreach (self::FUNNEL_KEY as $stage => $key) {
            $count = (int) ($reached[$key] ?? 0);
            $out[$stage] = $won > 0 && $count >= self::MIN_SAMPLE ? min(100.0, round($won / $count * 100, 1)) : null;
        }

        return $out;
    }

    /**
     * The longest-quiet leads of each stage, for the one-tap nudge. One windowed query for every
     * stage rather than a query per stage; ranked by how long they have been untouched.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function stalledLeads(): array
    {
        $ranked = $this->base()
            ->whereIn('leads.status', self::STAGES)
            ->whereRaw(PipelineOverview::stalledSql())
            ->select('leads.id', DB::raw(sprintf(
                'row_number() over (partition by leads.status order by coalesce(leads.last_contact_at, leads.created_at) asc) as stalled_rank',
            )));

        $ids = DB::query()->fromSub($ranked, 'ranked')->where('stalled_rank', '<=', self::STALLED_SHOWN)->pluck('id');

        if ($ids->isEmpty()) {
            return [];
        }

        return (clone $this->leads)->reorder()
            ->whereIn('leads.id', $ids)
            ->with(['assignee:id,uuid,name'])
            ->orderByRaw('coalesce(leads.last_contact_at, leads.created_at) asc')
            ->get()
            ->groupBy(fn ($lead) => $lead->status->value)
            ->map(fn ($group) => $group->map(fn ($lead) => [
                'id' => $lead->uuid,
                'name' => $lead->full_name,
                'idle_days' => (int) floor(($lead->last_contact_at ?? $lead->created_at)->diffInDays(now(), true)),
                'assignee' => $lead->assignee?->name,
                'whatsapp' => $lead->phone_normalized ? ltrim($lead->phone_normalized, '+') : null,
                'phone' => $lead->phone,
                'expected_value' => $lead->expected_value_minor === null ? null : $lead->expected_value_minor / 100,
            ])->values()->all())
            ->all();
    }

    private function base(): Builder
    {
        return (clone $this->leads)->reorder();
    }
}
