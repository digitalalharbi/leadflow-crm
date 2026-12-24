<?php

namespace App\Domain\Repairs;

use App\Domain\Leads\LeadMerger;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Models\DataRepair;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\ScheduledAction;
use App\Models\User;
use App\Services\Leads\PhoneNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Two live records whose phones normalise to the same key. The proposal is a merge of the newer into the older (a won
 * record is kept first), through the same `LeadMerger` a person uses — every message, call, note, follow-up and arrival
 * moves to the kept lead, nothing is deleted — plus a snapshot that makes it reversible: which rows moved, what the
 * kept lead held before, what the merge created, and the duplicate coming back from retirement.
 *
 * Why this is not caught on arrival: the unique index only knows one spelling of a number, so a record stored with the
 * number written another way (or with none normalised) slipped past it.
 */
class DuplicateRepair extends RepairKind
{
    /** Tables whose rows change owner in a merge (see LeadMerger). */
    private const MOVED = [
        'appointments', 'automation_action_logs', 'automation_runs', 'calls', 'file_shares', 'follow_ups',
        'import_rows', 'lead_activities', 'lead_engagements', 'lead_messages', 'lead_notes', 'lead_source_events', 'webhook_logs',
        'scheduled_actions', 'lead_answers', 'custom_field_values', 'conversion_exports',
    ];

    /** What the preview counts, because a person deciding to merge wants to see the history that will follow. */
    private const SHOWN = ['lead_messages', 'lead_notes', 'calls', 'follow_ups', 'appointments'];

    public function __construct(private LeadMerger $merger, private PhoneNormalizer $phones) {}

    public function key(): string
    {
        return 'duplicates';
    }

    private function tailSql(): string
    {
        return "right(regexp_replace(coalesce(phone_normalized, phone, ''), '[^0-9]', '', 'g'), 9)";
    }

    public function scan(?string $cursor, int $limit): array
    {
        $groups = Lead::query()->reorder()
            ->selectRaw($this->tailSql().' as tail, min(id) as first_id')
            ->whereRaw('length('.$this->tailSql().') = 9')
            ->groupByRaw($this->tailSql())
            ->havingRaw('count(*) > 1 and min(id) > ?', [(int) $cursor])
            ->orderByRaw('min(id)')->limit($limit)->get();

        $items = [];

        foreach ($groups as $group) {
            foreach ($this->members((string) $group->tail) as $keep => $duplicates) {
                foreach ($duplicates as $duplicate) {
                    $items[] = $this->proposal($this->leadsById($keep), $duplicate);
                }
            }
        }

        return ['items' => $items, 'next' => $groups->count() === $limit ? (string) $groups->last()->first_id : null];
    }

    public function find(string $key): ?Proposal
    {
        $dup = Lead::query()->where('uuid', $key)->first();

        if ($dup === null) {
            return null;
        }

        $tail = substr(preg_replace('/\D/', '', (string) ($dup->phone_normalized ?: $dup->phone)), -9);

        foreach ($this->members($tail) as $keep => $duplicates) {
            foreach ($duplicates as $duplicate) {
                if ($duplicate->is($dup)) {
                    return $this->proposal($this->leadsById($keep), $duplicate);
                }
            }
        }

        return null;
    }

    private array $byId = [];

    private function leadsById(int $id): Lead
    {
        return $this->byId[$id] ??= Lead::query()->findOrFail($id);
    }

    /**
     * Live leads of the workspace whose number reads the same once normalised, as the one to keep and those to merge into it.
     *
     * @return array<int,list<Lead>> kept lead id => duplicates
     */
    private function members(string $tail): array
    {
        if (strlen($tail) !== 9) {
            return [];
        }

        $leads = Lead::query()->reorder()->whereRaw($this->tailSql().' = ?', [$tail])->orderBy('id')->limit(20)->get();

        // The tail is a cheap net; the normaliser is the rule. Two numbers that merely end alike are not one person.
        // One person per project: the same number in another project is a second opportunity, not a duplicate.
        $byKey = $leads->groupBy(fn (Lead $l) => ($this->phones->normalize((string) ($l->phone_normalized ?: $l->phone)) ?? "unreadable-{$l->id}").'|'.(int) $l->project_id)
            ->filter(fn ($group) => $group->count() > 1);

        $out = [];

        foreach ($byKey as $group) {
            $keep = $group->sortBy([fn ($a, $b) => ($b->status === LeadStatus::Won) <=> ($a->status === LeadStatus::Won), fn ($a, $b) => $a->created_at <=> $b->created_at, fn ($a, $b) => $a->id <=> $b->id])->first();
            $this->byId[$keep->id] = $keep;
            $out[$keep->id] = $group->reject(fn (Lead $l) => $l->id === $keep->id)->values()->all();
        }

        return $out;
    }

    private function proposal(Lead $keep, Lead $dup): Proposal
    {
        $counts = (array) DB::selectOne('select '.implode(', ', array_map(fn ($t) => "(select count(*) from {$t} where lead_id = ?) as {$t}", self::SHOWN)), array_fill(0, count(self::SHOWN), $dup->id));

        return new Proposal('duplicates', $dup->uuid, (string) $dup->full_name,
            [['table' => 'leads', 'id' => $dup->id, 'field' => 'merged_into', 'before' => (string) $dup->full_name, 'after' => (string) $keep->full_name]],
            true, 'phone', [
                'keep' => ['key' => $keep->uuid, 'name' => $keep->full_name, 'status' => $keep->status?->value, 'created_at' => $keep->created_at?->toIso8601String()],
                'duplicate' => ['status' => $dup->status?->value, 'created_at' => $dup->created_at?->toIso8601String()],
                'moves' => array_map('intval', array_filter($counts)),
            ]);
    }

    public function apply(Proposal $proposal, User $by): ?array
    {
        $keep = Lead::query()->where('uuid', $proposal->extra['keep']['key'])->first();
        $dup = Lead::query()->where('uuid', $proposal->key)->first();

        if ($keep === null || $dup === null || $keep->is($dup)) {
            return null;
        }

        $tenant = (int) $keep->tenant_id;
        $moved = [];

        foreach (self::MOVED as $table) {
            $moved[$table] = DB::table($table)->where('lead_id', $dup->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $pending = ScheduledAction::withoutGlobalScopes()->where('lead_id', $dup->id)->where('status', ScheduledAction::PENDING)->pluck('id')->all();
        $fields = Edits::COLUMNS['leads'];
        $before = Edits::read('leads', $keep->id, $tenant, $fields);
        $lastActivity = (int) DB::table('lead_activities')->max('id');
        $lastSource = (int) DB::table('lead_source_events')->max('id');

        $this->merger->merge($keep, $dup, $by);

        $edits = Edits::diff('leads', $keep->id, $before, Edits::read('leads', $keep->id, $tenant, $fields));

        // A row "moved" only if it now belongs to the kept lead; what stayed (a duplicate answer to the same question) did not.
        $kept = [];

        foreach ($moved as $table => $ids) {
            $now = $ids === [] ? [] : DB::table($table)->whereIn('id', $ids)->where('lead_id', $keep->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

            if ($now !== []) {
                $kept[$table] = $now;
            }
        }

        $created = [
            'lead_source_events' => DB::table('lead_source_events')->where('lead_id', $keep->id)->where('id', '>', $lastSource)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'lead_activities' => DB::table('lead_activities')->where('lead_id', $keep->id)->where('type', ActivityType::Merged->value)->where('id', '>', $lastActivity)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];

        return [
            'edits' => $edits,
            'moved' => $kept,
            'notes' => ['duplicate_id' => $dup->id, 'keep_id' => $keep->id, 'created' => $created, 'scheduled_actions_cancelled' => count($pending)],
        ];
    }

    public function undo(DataRepair $repair): array
    {
        $tenant = (int) $repair->tenant_id;
        $notes = (array) $repair->notes;
        $dupId = (int) $notes['duplicate_id'];
        $keepId = (int) $notes['keep_id'];

        // The duplicate comes back from retirement first: if its number now collides, the whole undo stops here.
        DB::table('leads')->where('id', $dupId)->where('tenant_id', $tenant)->update(['deleted_at' => null, 'merged_into_id' => null, 'merged_at' => null, 'updated_at' => now()]);

        foreach ((array) $repair->moved as $table => $ids) {
            DB::table($table)->whereIn('id', $ids)->where('lead_id', $keepId)->update(['lead_id' => $dupId]);
        }

        foreach ((array) ($notes['created'] ?? []) as $table => $ids) {
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->where('lead_id', $keepId)->delete();
            }
        }

        $result = Edits::revert((array) $repair->edits, $tenant);
        $result['notes'] = ['scheduled_actions_not_restored' => (int) ($notes['scheduled_actions_cancelled'] ?? 0)];

        LeadActivity::create([
            'lead_id' => $keepId, 'user_id' => null, 'type' => ActivityType::Updated,
            'description' => 'أُلغي دمج سجل في هذا العميل من مركز التصحيح.', 'meta' => ['repair' => $repair->uuid],
        ]);

        return $result;
    }
}
