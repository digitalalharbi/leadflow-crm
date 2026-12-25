<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FollowUp;
use App\Models\Task;
use App\Models\User;
use App\Services\Work\TaskVisibility;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * One board over the two kinds of work that have a due time: call backs (follow-ups) and tasks. It adds no data of its
 * own. Both lists come from the same scopes the follow-ups and tasks screens use (`FollowUp::visibleTo`, `TaskVisibility`),
 * and the three counts are counted from the same queries the cards are read from, so a count and the cards behind it
 * cannot differ (unless `more` says the list was cut).
 *
 * A rep gets their own work only; whoever sees every lead also gets each person's load, with an optional single-person filter.
 */
class WorkBoardController extends Controller
{
    private const PER_BUCKET = 40;

    /** A lane the person opened in full: the cards behind its count, up to this many. */
    private const EXPANDED = 200;

    public function __construct(private TaskVisibility $visibility) {}

    public function show(Request $request)
    {
        $user = $request->user();
        $manager = $user->seesAllLeads();

        $data = $request->validate([
            'assignee' => ['nullable', 'uuid'],
            'expand' => ['nullable', 'array', 'max:3'],
            'expand.*' => ['string', 'in:overdue,today,upcoming'],
        ]);
        $expand = $data['expand'] ?? [];
        $person = null;
        if ($manager && ! empty($data['assignee'])) {
            $person = User::query()->where('tenant_id', $user->tenant_id)->where('uuid', $data['assignee'])->value('id');
        }

        $followUps = fn (): Builder => FollowUp::query()->visibleTo($user)->pending()->onOpenLead()
            ->when($person, fn ($q) => $q->where('follow_ups.assigned_to', $person));
        $tasks = fn (): Builder => $this->visibility->for($user)->where('status', 'open')
            ->when($person, fn ($q) => $q->where('assigned_to', $person));

        $end = WorkspaceDay::end();
        $now = now();

        $buckets = [
            'overdue' => [fn (Builder $q) => $q->where('due_at', '<', $now), fn (Builder $q) => $q->where('due_at', '<', $now)],
            'today' => [fn (Builder $q) => $q->whereBetween('due_at', [$now, $end]), fn (Builder $q) => $q->whereBetween('due_at', [$now, $end])],
            'upcoming' => [fn (Builder $q) => $q->where('due_at', '>', $end), fn (Builder $q) => $q->where(fn ($w) => $w->where('due_at', '>', $end)->orWhereNull('due_at'))],
        ];

        $counts = [];
        $more = [];
        $items = [];

        foreach ($buckets as $key => [$followUpRange, $taskRange]) {
            $cap = in_array($key, $expand, true) ? self::EXPANDED : self::PER_BUCKET;
            $fq = $followUpRange($followUps());
            $tq = $taskRange($tasks());

            $counts[$key] = (clone $fq)->count() + (clone $tq)->count();

            // Ranked on the server over every row of the lane, not over a page: a hot customer's call first, then the longest waiting.
            $rows = (clone $fq)->with(['lead:id,uuid,full_name,phone,phone_normalized,temperature', 'assignee:id,uuid,name'])
                ->orderByRaw('(exists (select 1 from leads where leads.id = follow_ups.lead_id and leads.temperature = ?)) desc', ['hot'])
                ->orderBy('due_at')->limit($cap)->get()
                ->map(fn (FollowUp $f) => $this->followUp($f, $key));
            $rows = $rows->concat(
                (clone $tq)->with(['lead:id,uuid,full_name,phone,phone_normalized,temperature', 'assignee:id,uuid,name'])
                    ->orderByRaw("(priority in ('urgent', 'high') or exists (select 1 from leads where leads.id = tasks.lead_id and leads.temperature = ?)) desc", ['hot'])
                    ->orderByRaw('due_at is null')->orderBy('due_at')->limit($cap)->get()
                    ->map(fn (Task $t) => $this->task($t, $key))
            )->sortBy([fn (array $a, array $b) => $b['hot'] <=> $a['hot'], fn (array $a, array $b) => ($a['due_at'] ?? '9999') <=> ($b['due_at'] ?? '9999')])->values();

            $shown = $rows->take($cap);
            $more[$key] = $counts[$key] > $shown->count();
            $items = array_merge($items, $shown->all());
        }

        return ApiResponse::success([
            'counts' => $counts,
            'more' => $more,
            'items' => $items,
            'load' => $manager ? $this->load($user, $now, $end) : null,
            'summary' => $this->summary($user, $followUps, $tasks, $now),
        ]);
    }

    /**
     * What the person should know before touching a card, counted over every open and every recently finished item
     * they may see: the longest wait, how many waiting calls belong to hot customers, what was finished in the last
     * seven days and how much of it was finished by its due time. A figure with nothing to measure is null, never 0.
     */
    private function summary(User $user, \Closure $followUps, \Closure $tasks, $now): array
    {
        $late = fn (Builder $q) => $q->where('due_at', '<', $now);
        $oldest = collect([$late($followUps())->min('due_at'), $late($tasks())->min('due_at')])->filter()->min();

        $hotLate = $late($followUps())->whereHas('lead', fn ($l) => $l->where('temperature', 'hot'))->count()
            + $late($tasks())->whereHas('lead', fn ($l) => $l->where('temperature', 'hot'))->count();

        $since = $now->copy()->subDays(7);
        $doneFollowUps = fn (): Builder => FollowUp::query()->visibleTo($user)->where('status', FollowUp::COMPLETED)->where('completed_at', '>=', $since);
        $doneTasks = fn (): Builder => $this->visibility->for($user)->where('status', 'done')->where('completed_at', '>=', $since);

        $done = $doneFollowUps()->count() + $doneTasks()->count();
        $measured = $doneFollowUps()->whereNotNull('due_at')->count() + $doneTasks()->whereNotNull('due_at')->count();
        $onTime = $doneFollowUps()->whereNotNull('due_at')->whereColumn('completed_at', '<=', 'due_at')->count()
            + $doneTasks()->whereNotNull('due_at')->whereColumn('completed_at', '<=', 'due_at')->count();

        return [
            'oldest_overdue_hours' => $oldest ? (int) Carbon::parse($oldest)->diffInHours($now) : null,
            'hot_overdue' => $hotLate,
            'done_7d' => $done,
            'on_time_pct' => $measured > 0 ? (int) round($onTime / $measured * 100) : null,
        ];
    }

    /** Each person's open work by urgency, for someone who sees every lead. Their own tenant only, by the model scope. */
    private function load(User $user, $now, $end): array
    {
        $tally = [];
        $add = function ($rows) use (&$tally) {
            foreach ($rows as $r) {
                $k = $r->assigned_to ?? 0;
                $tally[$k] ??= ['overdue' => 0, 'today' => 0, 'upcoming' => 0];
                foreach (['overdue', 'today', 'upcoming'] as $b) {
                    $tally[$k][$b] += (int) $r->{$b};
                }
            }
        };

        $add(FollowUp::query()->visibleTo($user)->pending()->onOpenLead()->groupBy('follow_ups.assigned_to')->selectRaw(
            'follow_ups.assigned_to, count(*) filter (where due_at < ?) as overdue, count(*) filter (where due_at between ? and ?) as today, count(*) filter (where due_at > ?) as upcoming',
            [$now, $now, $end, $end]
        )->get());

        $add($this->visibility->for($user)->where('status', 'open')->groupBy('tasks.assigned_to')->selectRaw(
            'tasks.assigned_to, count(*) filter (where due_at < ?) as overdue, count(*) filter (where due_at between ? and ?) as today, count(*) filter (where due_at > ? or due_at is null) as upcoming',
            [$now, $now, $end, $end]
        )->get());

        $names = User::query()->where('tenant_id', $user->tenant_id)->whereIn('id', array_keys($tally))->get(['id', 'uuid', 'name'])->keyBy('id');

        return collect($tally)->map(fn (array $t, $id) => ['id' => $names[$id]->uuid ?? null, 'name' => $names[$id]->name ?? null] + $t)
            ->filter(fn (array $row) => $row['id'] !== null)
            ->sortByDesc(fn (array $row) => [$row['overdue'], $row['today']])->values()->all();
    }

    private function lead($lead): ?array
    {
        return $lead ? [
            'id' => $lead->uuid,
            'name' => $lead->full_name,
            'phone' => $lead->phone,
            'whatsapp' => $lead->phone_normalized ? ltrim($lead->phone_normalized, '+') : null,
            'temperature' => $lead->temperature?->value,
        ] : null;
    }

    private function person($user): ?array
    {
        return $user ? ['id' => $user->uuid, 'name' => $user->name] : null;
    }

    private function followUp(FollowUp $f, string $bucket): array
    {
        return [
            'kind' => 'follow_up', 'id' => $f->uuid, 'bucket' => $bucket, 'title' => null, 'note' => $f->note, 'priority' => null, 'hot' => $f->lead?->temperature?->value === 'hot',
            'due_at' => $f->due_at?->toIso8601String(), 'lead' => $this->lead($f->lead), 'assignee' => $this->person($f->assignee),
        ];
    }

    private function task(Task $t, string $bucket): array
    {
        return [
            'kind' => 'task', 'id' => $t->uuid, 'bucket' => $bucket, 'title' => $t->title, 'note' => $t->notes, 'priority' => $t->priority, 'hot' => in_array($t->priority, ['urgent', 'high'], true) || $t->lead?->temperature?->value === 'hot',
            'due_at' => $t->due_at?->toIso8601String(), 'lead' => $this->lead($t->lead), 'assignee' => $this->person($t->assignee),
        ];
    }
}
