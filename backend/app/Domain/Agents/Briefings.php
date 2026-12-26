<?php

namespace App\Domain\Agents;

use App\Domain\Leads\LeadCounters;
use App\Domain\Tracking\PlatformCapabilities;
use App\Domain\Work\MyDay;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Two agent reads that explain themselves: who is about to be lost, and what to do first today.
 *
 * Both are computed on the server over every lead the person is allowed to see (a rep: the leads assigned to them;
 * a manager: the workspace), never over the rows a screen happened to load, and every number is a {@see LeadCounters}
 * rule, so a finding's count is the length of the list it opens. They use no language model and say so (`uses_ai`),
 * so nothing here is shown as intelligence it is not. Each finding names its evidence, says why in numbers, and carries
 * a proposal in the shape of a recommended action. Nothing is sent, spent, changed or deleted by reading one; a
 * proposal becomes a recommended action only when a manager files it, and a person approves it from there.
 */
final class Briefings
{
    /**
     * metric → [action, who it is for]. The order is the order of cost: a hot lead nobody owns first.
     * Every one is an ordinary (not sensitive) action: working the lead is the person's own job.
     */
    public const RISKS = [
        'hot_unassigned' => ['assign_leads', 'manager'],
        'no_reply_48h' => ['follow_up', 'sales'],
        'overdue' => ['follow_up', 'sales'],
        'reply_waiting' => ['follow_up', 'sales'],
        'stalled' => ['follow_up', 'manager'],
    ];

    private const SAMPLE = 5;

    public function __construct(private MyDay $day) {}

    /** @return array<string,mixed> */
    public function lostRisk(User $user): array
    {
        $timezone = LeadCounters::timezoneFor($user);
        $target = LeadCounters::targetFor($user);
        $scope = fn (): Builder => Lead::query()->reorder()->visibleTo($user);
        $counts = LeadCounters::tally($scope(), array_merge(['open'], array_keys(self::RISKS)), $timezone, $target);
        $findings = [];

        foreach (self::RISKS as $metric => [$action, $role]) {
            $count = $counts[$metric];

            if ($count === 0) {
                continue;
            }

            $sample = LeadCounters::apply($scope(), $metric, $timezone, $target)
                ->with('project:id,uuid,name')
                ->orderByRaw('coalesce(leads.last_contact_at, leads.created_at) asc')
                ->orderBy('leads.id')
                ->limit(self::SAMPLE)
                ->get();

            $share = LeadCounters::rate($count, $counts['open']);

            $findings[] = [
                'metric' => $metric,
                'count' => $count,
                'share_of_open' => $share,
                'why' => $this->why($metric, $count, $counts['open'], $share),
                'evidence' => $sample->map(fn (Lead $lead) => [
                    'id' => $lead->uuid,
                    'name' => $lead->full_name,
                    'project' => $lead->project ? ['id' => $lead->project->uuid, 'name' => $lead->project->name] : null,
                    'temperature' => $lead->temperature?->value,
                    'days_idle' => (int) floor(($lead->last_contact_at ?? $lead->created_at)->diffInDays(now(), true)),
                ])->all(),
                // Where the count sits: the sources, campaigns and ads holding most of it, each with the list it opens.
                'scopes' => $this->scopes($scope(), $metric, $timezone, $target),
                // The shape a recommended action takes; filed by a manager, approved by a person, measured on this same rule.
                'proposal' => ['signal_kind' => 'agent', 'signal_ref' => 'lost_risk:'.$metric, 'action' => $action, 'owner_role' => $role, 'metric' => $metric, 'sensitive' => false],
            ];
        }

        return [
            'agent' => 'lost_risk',
            'uses_ai' => false,
            'basis' => 'rules',
            'scope' => $user->seesAllLeads() ? 'workspace' : 'mine',
            'open' => $counts['open'],
            'findings' => $findings,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public function todayPriorities(User $user, int $limit = 7): array
    {
        $board = $this->day->board($user);
        $items = array_slice($board['items'], 0, max(1, min($limit, 20)));

        return [
            'agent' => 'today_priorities',
            'uses_ai' => false,
            'basis' => 'queue',
            'scope' => 'mine',
            'counts' => $board['counts'],
            'items' => array_map(fn (array $item) => [
                'id' => $item['id'],
                'name' => $item['name'],
                'project' => $item['project'],
                'kind' => $item['kind'],
                'kinds' => $item['kinds'],
                'temperature' => $item['temperature'],
                'due_at' => $item['due_at'],
                'minutes_left' => $item['sla']['minutes_left'] ?? null,
                'why' => $this->whyToday($item),
            ], $items),
            'truncated' => $board['truncated'],
            'generated_at' => $board['generated_at'],
        ];
    }

    /**
     * The biggest sources (platform families), campaigns and ads behind one rule's count. Each is a figure of the same
     * rule over the same leads the person may see, and `list` opens exactly those leads, so the number on a chip is the
     * length of the list it opens. A recommended action filed on one carries it as its scope and is measured there.
     *
     * @return list<array{kind:string,ref:string,label:string,count:int,list:string}>
     */
    private function scopes(Builder $scope, string $metric, string $timezone, int $target): array
    {
        $out = [];
        $base = fn (): Builder => LeadCounters::apply(clone $scope, $metric, $timezone, $target)->reorder();

        $bySource = [];
        foreach ($base()->whereNotNull('leads.platform')->selectRaw('leads.platform as ref, count(*) as n')->groupBy('leads.platform')->get() as $row) {
            $family = PlatformCapabilities::sourceOf($row->ref) ?? strtolower((string) $row->ref);
            $bySource[$family] = ($bySource[$family] ?? 0) + (int) $row->n;
        }
        arsort($bySource);
        foreach (array_slice($bySource, 0, 2, true) as $family => $n) {
            $values = PlatformCapabilities::valuesOf($family) ?: [$family];
            $out[] = ['kind' => 'source', 'ref' => (string) $family, 'label' => (string) $family, 'count' => $n,
                'list' => "/leads?view={$metric}&".implode('&', array_map(fn ($v) => 'platform[]='.rawurlencode($v), $values))];
        }

        foreach (['campaign' => ['campaign_id', 'campaign_name', 'campaign_ref'], 'ad' => ['ad_id', 'ad_name', 'ad_ref']] as $kind => [$id, $name, $param]) {
            $rows = $base()->whereNotNull("leads.{$id}")->where("leads.{$id}", '!=', '')
                ->selectRaw("leads.{$id} as ref, max(leads.{$name}) as label, count(*) as n")->groupBy("leads.{$id}")->orderByDesc('n')->orderBy('ref')->limit(1)->get();
            foreach ($rows as $row) {
                $out[] = ['kind' => $kind, 'ref' => (string) $row->ref, 'label' => (string) ($row->label ?: $row->ref), 'count' => (int) $row->n,
                    'list' => "/leads?view={$metric}&{$param}=".rawurlencode((string) $row->ref)];
            }
        }

        return $out;
    }

    private function why(string $metric, int $count, int $open, ?float $share): string
    {
        $of = $share === null ? '' : " ({$share}% من المفتوحين)";

        return match ($metric) {
            'hot_unassigned' => "{$count} عميل حار ما له مندوب{$of}: كل ساعة تأخير تقرّبه من المنافس.",
            'no_reply_48h' => "{$count} عميل كلّمناه ولا ردّ بعد يومين{$of}: يحتاج محاولة بقناة ثانية.",
            'overdue' => "{$count} متابعة وعدنا بها وفاتت{$of}.",
            'reply_waiting' => "{$count} عميل كتب وما أحد ردّ عليه{$of}.",
            'stalled' => "{$count} عميل واقف في مرحلته بدون حركة{$of}.",
            default => "{$count} عميل{$of}.",
        };
    }

    /** Minutes as a person says them: under an hour in minutes, under two days in hours, then days. */
    private static function span(int $minutes): string
    {
        return match (true) {
            $minutes < 60 => "{$minutes} دقيقة",
            $minutes < 2880 => intdiv($minutes, 60).' ساعة',
            default => intdiv($minutes, 1440).' يوم',
        };
    }

    /** @param  array<string,mixed>  $item */
    private function whyToday(array $item): string
    {
        $left = $item['sla']['minutes_left'] ?? null;

        return match ($item['kind']) {
            'first_contact' => $left === null ? 'عميل جديد ما اتصلنا فيه.' : ($left < 0 ? 'عميل جديد تأخرنا عليه '.self::span(abs((int) $left)).' عن هدف أول اتصال.' : 'عميل جديد باقي '.self::span((int) $left).' على هدف أول اتصال.'),
            'reply' => 'العميل كتب وينتظر ردًا.',
            'appointment' => 'عنده زيارة اليوم.',
            'ready' => 'جاهز للزيارة: أبدى اهتمامًا واضحًا.',
            'overdue' => 'متابعة وعدنا بها وفاتت.',
            'today' => 'متابعة مستحقة اليوم.',
            'unassigned' => 'ما له مندوب، تقدر تاخذه.',
            default => 'يحتاج عمل اليوم.',
        };
    }

    /**
     * Where the funnel loses people, from the leads the person may see: each step is a LeadCounters rule and each rate is
     * taken from the step before it (never from the top), so a rate is "of those who got here, how many went on".
     *
     * @return array<string,mixed>
     */
    public function conversion(User $user): array
    {
        $timezone = LeadCounters::timezoneFor($user);
        $target = LeadCounters::targetFor($user);
        $steps = ['attempted', 'reached', 'cohort_qualified', 'cohort_visit', 'cohort_won'];
        $tally = LeadCounters::tally(Lead::query()->reorder()->visibleTo($user), $steps, $timezone, $target);
        $rows = [];
        $previous = $tally['total'];
        $previousKey = 'total';

        foreach ($steps as $key) {
            $rows[] = ['step' => $key, 'count' => $tally[$key], 'from' => $previousKey, 'rate' => LeadCounters::rate($tally[$key], $previous), 'lost' => max(0, $previous - $tally[$key])];
            $previous = $tally[$key];
            $previousKey = $key;
        }

        // The biggest leak is the step that loses the most people, only judged where there is someone to lose.
        $leak = collect($rows)->filter(fn ($r) => $r['lost'] > 0)->sortByDesc('lost')->first();

        return [
            'agent' => 'conversion',
            'uses_ai' => false,
            'basis' => 'rules',
            'scope' => $user->seesAllLeads() ? 'workspace' : 'mine',
            'total' => $tally['total'],
            'steps' => $rows,
            'biggest_leak' => $leak['step'] ?? null,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * One customer's journey as counts and days: where they are, what has been tried, how long since. Read only for a
     * lead the person may see (another workspace's or another rep's lead is simply not found).
     *
     * @return array<string,mixed>|null
     */
    public function journey(User $user, string $leadUuid): ?array
    {
        $lead = Lead::query()->visibleTo($user)->where('uuid', $leadUuid)->first();

        if (! $lead) {
            return null;
        }

        $messages = LeadMessage::query()->where('lead_id', $lead->id)->selectRaw("count(*) filter (where direction = 'outbound') as out, count(*) filter (where direction = 'inbound') as inb")->first();
        $activities = LeadActivity::query()->where('lead_id', $lead->id)->count();

        return [
            'agent' => 'journey',
            'uses_ai' => false,
            'basis' => 'rules',
            'lead' => $lead->uuid,
            'facts' => [
                'stage' => $lead->status?->value,
                'temperature' => $lead->temperature?->value,
                'age_days' => (int) floor($lead->created_at->diffInDays(now(), true)),
                'days_since_contact' => $lead->last_contact_at ? (int) floor($lead->last_contact_at->diffInDays(now(), true)) : null,
                'messages_out' => (int) ($messages->out ?? 0),
                'messages_in' => (int) ($messages->inb ?? 0),
                'activities' => $activities,
                'has_owner' => $lead->assigned_to !== null,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
