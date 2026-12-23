<?php

namespace App\Domain\Repairs;

use App\Enums\ActivityType;
use App\Models\DataRepair;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one door for repairing historical data.
 *
 * Detect and propose never write. Applying is a person's act: each repair is recomputed at the moment of the press (so a
 * stale preview cannot write), written inside one transaction together with its record (the previous values, who, when
 * and the thirty days in which it can be undone), and audited. Applying the same subject twice finds nothing the second
 * time. A call takes a few dozen subjects at most, so a large backlog is worked in small batches that a weak server carries.
 */
class RepairCentre
{
    public const BATCH = 40;

    /** Subjects one apply call may take. */
    public const MAX_APPLY = 40;

    /** @var array<string,RepairKind> */
    private array $kinds = [];

    public function __construct(AttributionRepair $attribution, DuplicateRepair $duplicates, StuckStateRepair $state, StuckMessageRepair $messages, CounterRepair $counts, private AuditLogger $audit)
    {
        foreach ([$attribution, $duplicates, $state, $messages, $counts] as $kind) {
            $this->kinds[$kind->key()] = $kind;
        }
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->kinds);
    }

    public function kind(string $key): RepairKind
    {
        return $this->kinds[$key] ?? throw new InvalidArgumentException("Unknown repair kind {$key}");
    }

    /**
     * One card per problem type: how many proposals the first batch holds (more when `more` is true) and how many only a person can settle.
     *
     * @return list<array<string,mixed>>
     */
    public function summary(User $viewer): array
    {
        return Cache::remember($this->cacheKey($viewer->tenant_id), 45, function () {
            return collect($this->kinds)->map(function (RepairKind $kind) {
                $scan = $kind->scan(null, self::BATCH * 2);
                $items = collect($scan['items']);

                return [
                    'kind' => $kind->key(),
                    'fixable' => $items->where('applicable', true)->count(),
                    'needs_person' => $items->where('applicable', false)->count(),
                    'more' => $scan['next'] !== null,
                ];
            })->values()->all();
        });
    }

    /** @return array{items:list<array>,next:?string,meta:array} */
    public function preview(string $kind, ?string $cursor, ?User $viewer): array
    {
        $k = $this->kind($kind);
        $scan = $k->scan($cursor, self::BATCH);

        return [
            'items' => array_map(fn (Proposal $p) => $p->toArray(), $scan['items']),
            'next' => $scan['next'],
            'meta' => $cursor === null ? $k->meta($viewer) : [],
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return array{applied:list<string>,skipped:int}
     */
    public function apply(string $kind, array $keys, User $by): array
    {
        $k = $this->kind($kind);
        $applied = [];
        $skipped = 0;

        foreach (array_slice(array_values(array_unique($keys)), 0, self::MAX_APPLY) as $key) {
            // Recomputed now, from the rows as they are now, never from what a screen remembers.
            $proposal = $k->find((string) $key);

            if ($proposal === null || ! $proposal->applicable) {
                $skipped++;

                continue;
            }

            $repair = DB::transaction(function () use ($k, $proposal, $by) {
                $result = $k->apply($proposal, $by);

                if ($result === null) {
                    return null;
                }

                $repair = DataRepair::create([
                    'kind' => $k->key(), 'subject_key' => $proposal->key, 'subject_label' => mb_substr($proposal->label, 0, 190),
                    'status' => DataRepair::APPLIED, 'edits' => $result['edits'], 'moved' => $result['moved'] ?? null, 'notes' => $result['notes'] ?? null,
                    'applied_by' => $by->id, 'applied_at' => now(), 'expires_at' => now()->addDays(DataRepair::UNDO_DAYS),
                ]);

                $this->note($result['edits'], $repair, 'صُحّحت بيانات هذا العميل من مركز التصحيح.', $by);
                $this->audit->log('data_repair.applied', $by, $repair, ['kind' => $k->key(), 'subject' => $proposal->label, 'fields' => collect($result['edits'])->pluck('field')->unique()->values()->all()]);

                return $repair;
            });

            $repair === null ? $skipped++ : $applied[] = $repair->uuid;
        }

        Cache::forget($this->cacheKey($by->tenant_id));

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    /** @return array{restored:int,conflicts:int,notes?:array} */
    public function undo(DataRepair $repair, User $by): array
    {
        if (! $repair->canUndo()) {
            throw new InvalidArgumentException('expired_or_undone');
        }

        $result = DB::transaction(function () use ($repair, $by) {
            $result = $this->kind($repair->kind)->undo($repair);

            $repair->forceFill(['status' => DataRepair::UNDONE, 'undone_by' => $by->id, 'undone_at' => now()])->save();
            $this->note((array) $repair->edits, $repair, 'أُلغي تصحيح بيانات هذا العميل.', $by);
            $this->audit->log('data_repair.undone', $by, $repair, ['kind' => $repair->kind, 'restored' => $result['restored'], 'conflicts' => $result['conflicts']]);

            return $result;
        });

        Cache::forget($this->cacheKey($by->tenant_id));

        return $result;
    }

    /** The lead's own timeline says a repair touched it. */
    private function note(array $edits, DataRepair $repair, string $text, User $by): void
    {
        $leadId = collect($edits)->firstWhere('table', 'leads')['id'] ?? null;

        if ($leadId === null || $repair->kind === 'duplicates') {
            return;
        }

        if (Lead::withoutGlobalScopes()->where('tenant_id', $by->tenant_id)->whereKey($leadId)->exists()) {
            LeadActivity::create(['lead_id' => $leadId, 'user_id' => $by->id, 'type' => ActivityType::Updated, 'description' => $text, 'meta' => ['repair' => $repair->uuid, 'kind' => $repair->kind]]);
        }
    }

    private function cacheKey(int $tenantId): string
    {
        return "data-repairs:summary:{$tenantId}";
    }
}
