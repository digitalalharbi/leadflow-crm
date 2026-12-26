<?php

namespace App\Domain\Audit;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who did what, to what, from what to what, when — and through which door.
 *
 * Two records already say it, written for different reasons: the audit log (people changing the
 * workspace — roles, rules, reports, spend, links) and each lead's own history (an assignment, a
 * stage, a reservation, a visit). A manager asking "who moved that?" should not have to know which
 * of the two to open, so this reads both into one shape and one list, newest first.
 *
 *   category   assignment · status · reservation · visit · deal · automation · reports · permissions · campaigns · other
 *   source     user (a person pressed it) · automation (a rule or the journey did) · system (a sweep)
 */
class AuditTrail
{
    public const CATEGORIES = ['assignment', 'status', 'reservation', 'visit', 'deal', 'automation', 'reports', 'permissions', 'campaigns', 'other'];

    /** Lead activity types this trail reports, and the category of each. */
    private const ACTIVITY = [
        'assigned' => 'assignment', 'status_changed' => 'status', 'won' => 'status', 'lost' => 'status', 'handed_off' => 'assignment', 'merged' => 'status',
        'reservation_created' => 'reservation', 'reservation_updated' => 'reservation', 'visit_updated' => 'visit', 'appointment_created' => 'visit',
        'interest_changed' => 'status',
    ];

    /**
     * @param  array{category?:?string, from?:?CarbonInterface, to?:?CarbonInterface, actor?:?int, source?:?string, bucket?:?string}  $filters
     * @return list<array<string,mixed>>
     */
    public function entries(array $filters = [], int $limit = 100): array
    {
        $rows = [];

        foreach ($this->fromAuditLog($filters, $limit) as $row) {
            $rows[] = $row;
        }

        foreach ($this->fromActivities($filters, $limit) as $row) {
            $rows[] = $row;
        }

        usort($rows, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return array_slice($rows, 0, $limit);
    }

    /**
     * What the window holds, counted in the database over everything the workspace may read — not over the rows a page
     * of the list happens to carry. A card's figure is the number of rows its filter opens: `total` answers the same
     * filters `entries()` applies, and the groups ignore the filters they are the choices of.
     *
     * @param  array{from?:?CarbonInterface, to?:?CarbonInterface}  $window
     * @return array{total:int, categories:array<string,int>, sources:array<string,int>, actors:list<array{id:string,name:string,count:int}>, buckets:list<array{key:string,count:int}>, monthly:bool}
     */
    public function summary(array $window, bool $monthly, array $filters = []): array
    {
        $categories = array_fill_keys(self::CATEGORIES, 0);
        foreach ($this->auditBase($window)->selectRaw('action, count(*) as n')->groupBy('action')->pluck('n', 'action') as $action => $n) {
            $categories[$this->categoryOf((string) $action)] += (int) $n;
        }
        foreach ($this->activityBase($window)->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type') as $type => $n) {
            $categories[self::ACTIVITY[$type instanceof \BackedEnum ? $type->value : (string) $type] ?? 'other'] += (int) $n;
        }

        $sources = ['user' => 0, 'automation' => 0, 'system' => 0];
        foreach ($this->auditBase($window)->selectRaw("case when user_id is null then 'system' else 'user' end as s, count(*) as n")->groupBy('s')->pluck('n', 's') as $k => $n) {
            $sources[$k] += (int) $n;
        }
        foreach ($this->activityBase($window)->selectRaw("case when user_id is not null then 'user' when meta->>'by' = 'sla' then 'system' else 'automation' end as s, count(*) as n")->groupBy('s')->pluck('n', 's') as $k => $n) {
            $sources[$k] += (int) $n;
        }

        $byUser = [];
        foreach ([$this->auditBase($window), $this->activityBase($window)] as $query) {
            foreach ($query->whereNotNull('user_id')->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id') as $id => $n) {
                $byUser[$id] = ($byUser[$id] ?? 0) + (int) $n;
            }
        }
        arsort($byUser);
        $names = User::query()->whereIn('id', array_slice(array_keys($byUser), 0, 8))->get(['id', 'uuid', 'name'])->keyBy('id');
        $actors = [];
        foreach (array_slice($byUser, 0, 8, true) as $id => $n) {
            if ($names->has($id)) {
                $actors[] = ['id' => $names[$id]->uuid, 'name' => $names[$id]->name, 'count' => $n];
            }
        }

        $format = $monthly ? 'YYYY-MM' : 'YYYY-MM-DD';
        $days = [];
        foreach ([$this->auditBase($window), $this->activityBase($window)] as $query) {
            foreach ($query->selectRaw('to_char(created_at, ?) as d, count(*) as n', [$format])->groupBy('d')->pluck('n', 'd') as $d => $n) {
                $days[$d] = ($days[$d] ?? 0) + (int) $n;
            }
        }
        ksort($days);
        $buckets = array_map(fn ($k, $n) => ['key' => (string) $k, 'count' => $n], array_keys($days), array_values($days));

        return [
            'total' => $this->count($filters + $window),
            'categories' => $categories,
            'sources' => $sources,
            'actors' => $actors,
            'buckets' => array_slice($buckets, -30),
            'monthly' => $monthly,
        ];
    }

    /** How many rows the given filters open: the same ones `entries()` reads. */
    public function count(array $filters): int
    {
        return $this->filteredAudit($filters)->count() + $this->filteredActivities($filters)->count();
    }

    private function auditBase(array $window): Builder
    {
        return AuditLog::query()->where('action', 'not like', 'auth.%')
            ->when($window['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($window['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d));
    }

    private function activityBase(array $window): Builder
    {
        return LeadActivity::query()->whereIn('type', array_keys(self::ACTIVITY))
            ->when($window['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($window['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d));
    }

    private function bucket(Builder $q, ?string $bucket): Builder
    {
        return $q->when($bucket, fn ($q, $b) => $q->whereRaw('to_char(created_at, ?) = ?', [strlen($b) === 7 ? 'YYYY-MM' : 'YYYY-MM-DD', $b]));
    }

    private function filteredAudit(array $filters): Builder
    {
        $q = $this->auditBase($filters)->when($filters['actor'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', $a))
            ->when($filters['lead'] ?? null, fn ($q, $id) => $q->where('auditable_type', (new Lead)->getMorphClass())->where('auditable_id', $id));
        $category = $filters['category'] ?? null;
        $source = $filters['source'] ?? null;

        if ($source === 'automation') {
            $q->whereRaw('1 = 0');
        } elseif ($source === 'user') {
            $q->whereNotNull('user_id');
        } elseif ($source === 'system') {
            $q->whereNull('user_id');
        }

        if ($category !== null) {
            // The category is read from the action's name, so the choice is made on the names the window holds.
            $actions = $this->auditBase($filters)->distinct()->pluck('action')->filter(fn ($a) => $this->categoryOf((string) $a) === $category)->values()->all();
            $q->whereIn('action', $actions);
        }

        return $this->bucket($q, $filters['bucket'] ?? null);
    }

    private function filteredActivities(array $filters): Builder
    {
        $category = $filters['category'] ?? null;
        $source = $filters['source'] ?? null;
        $types = array_keys(array_filter(self::ACTIVITY, fn (string $c) => $category === null || $c === $category));

        $q = $this->activityBase($filters)->whereIn('type', $types)->when($filters['actor'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['lead'] ?? null, fn ($q, $id) => $q->where('lead_id', $id))
            // An activity's action is "lead.<type>"; any other action name matches none of them.
            ->when($filters['action'] ?? null, fn ($q, $a) => str_starts_with($a, 'lead.') ? $q->where('type', substr($a, 5)) : $q->whereRaw('1 = 0'));

        if ($source === 'user') {
            $q->whereNotNull('user_id');
        } elseif ($source === 'system') {
            $q->whereNull('user_id')->whereRaw("meta->>'by' = 'sla'");
        } elseif ($source === 'automation') {
            $q->whereNull('user_id')->whereRaw("coalesce(meta->>'by', '') <> 'sla'");
        }

        return $this->bucket($q, $filters['bucket'] ?? null);
    }

    /** @return list<array<string,mixed>> */
    private function fromAuditLog(array $filters, int $limit): array
    {
        return $this->filteredAudit($filters)->with('user:id,name')
            ->latest('id')->limit($limit)->get()
            ->map(function (AuditLog $log) {
                $c = (array) ($log->changes ?? []);

                return [
                    'id' => 'a'.$log->id,
                    'at' => $log->created_at->toIso8601String(),
                    'category' => $this->categoryOf($log->action),
                    'action' => $log->action,
                    'actor' => $log->user?->name,
                    'subject' => $c['name'] ?? $c['lead'] ?? null,
                    'before' => $this->shown($c['before'] ?? null),
                    'after' => $this->shown($c['after'] ?? ($c['role'] ?? null)),
                    'source' => $log->user_id === null ? 'system' : 'user',
                    'lead_id' => null,
                ];
            })->all();
    }

    /** @return list<array<string,mixed>> */
    private function fromActivities(array $filters, int $limit): array
    {
        return $this->filteredActivities($filters)->with(['user:id,name', 'lead:id,uuid,full_name'])
            ->latest('id')->limit($limit)->get()
            ->map(function (LeadActivity $a) {
                $m = (array) ($a->meta ?? []);
                $type = $a->type->value;

                return [
                    'id' => 'l'.$a->id,
                    'at' => $a->created_at->toIso8601String(),
                    'category' => self::ACTIVITY[$type] ?? 'other',
                    'action' => "lead.{$type}",
                    'actor' => $a->user?->name,
                    'subject' => $a->lead?->full_name,
                    'before' => $this->shown($m['from'] ?? $m['from_name'] ?? null),
                    'after' => $this->shown($m['to'] ?? $m['assigned_to_name'] ?? ($m['outcome'] ?? null)),
                    // A person pressed it, a rule or the journey did, or a sweep (the SLA ladder) did.
                    'source' => $a->user_id !== null ? 'user' : (($m['by'] ?? null) === 'sla' ? 'system' : 'automation'),
                    'lead_id' => $a->lead?->uuid,
                ];
            })->all();
    }

    private function categoryOf(string $action): string
    {
        return match (true) {
            str_starts_with($action, 'user.') => 'permissions',
            str_starts_with($action, 'report_share.') => 'reports',
            str_starts_with($action, 'automation_rule.'), str_starts_with($action, 'project.automation'), $action === 'project.scoring_changed', $action === 'project.thresholds_changed' => 'automation',
            str_starts_with($action, 'campaign'), str_starts_with($action, 'action_proposal.'), str_starts_with($action, 'self_approval.'), str_starts_with($action, 'tracking_link.'), str_starts_with($action, 'partner.'), str_starts_with($action, 'anomaly.') => 'campaigns',
            $action === 'lead.deal_value_changed' => 'deal',
            str_starts_with($action, 'lead.') => 'status',
            default => 'other',
        };
    }

    /** A before/after as something a row can show: a word, a number, or a short summary of a record. */
    private function shown(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_scalar($value)) {
            return mb_substr((string) $value, 0, 80);
        }

        $pairs = collect((array) $value)->filter(fn ($v) => is_scalar($v) && $v !== null)->map(fn ($v, $k) => is_string($k) ? "{$k}: ".(is_bool($v) ? ($v ? 'on' : 'off') : $v) : (string) $v);

        return mb_substr($pairs->take(4)->implode(' · '), 0, 120);
    }
}
