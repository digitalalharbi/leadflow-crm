<?php

namespace App\Domain\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\LeadTemperature;
use App\Events\LeadFeedUpdate;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadAssignmentService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * One action on one lead, exactly as when it is done by hand — the single place the bulk bar and the background run
 * both come to, so ten leads ticked on a page and four thousand matched by a filter obey the same policy, the same
 * stage logic and write the same history rows.
 */
class BulkLeadActions
{
    public const ACTIONS = ['assign', 'status', 'temperature', 'tags', 'delete'];

    public const DONE = 'done';

    public function __construct(
        private StageChanger $stages,
        private LeadAssignmentService $assignment,
        private ActivityLogger $activities,
        private LeadTags $tags,
        private AuditLogger $audit,
    ) {}

    /**
     * One nudge for the whole action, not one per lead: other screens open on this workspace refetch their lists.
     * A run over thousands of leads must not become thousands of broadcasts.
     */
    public function announce(User $by): void
    {
        $tenantUuid = Tenant::withoutGlobalScopes()->whereKey($by->tenant_id)->value('uuid');

        if ($tenantUuid !== null) {
            LeadFeedUpdate::dispatch('lead.bulk', '', $tenantUuid);
        }
    }

    /** The assignee a bulk assignment names, resolved inside the person's own company; null clears the owner. */
    public function assignee(User $by, ?string $uuid): ?User
    {
        if (blank($uuid)) {
            return null;
        }

        $assignee = User::where('tenant_id', $by->tenant_id)->where('uuid', $uuid)->where('is_active', true)->first();

        if (! $assignee) {
            throw ValidationException::withMessages(['assigned_to' => ['This user is not available.']]);
        }

        return $assignee;
    }

    /**
     * @param  array<string, mixed>  $data  the validated payload (status, lost_reason_id, temperature, add_tags, …)
     * @return string 'done', or why nothing changed: 'forbidden', 'invalid', 'unchanged'
     */
    public function apply(Lead $lead, string $action, array $data, ?User $assignee, User $by): string
    {
        $ability = match ($action) {
            'assign' => 'assign',
            'delete' => 'delete',
            default => 'update',
        };

        if (! Gate::forUser($by)->allows($ability, $lead)) {
            return 'forbidden';
        }

        try {
            $changed = match ($action) {
                'assign' => $this->assignOne($lead, $assignee, $by),
                'status' => $this->statusOne($lead, $data, $by),
                'temperature' => $this->temperatureOne($lead, LeadTemperature::from($data['temperature']), $by),
                'tags' => $this->tagsOne($lead, $data, $by),
                'delete' => $this->deleteOne($lead, $by),
            };
        } catch (ValidationException) {
            return 'invalid';
        }

        return $changed ? self::DONE : 'unchanged';
    }

    /**
     * What apply() would answer, without changing anything: 'done', or why a lead would be left alone. A stage move is
     * reported as 'done' when the stage differs; the stage rules themselves can still refuse it at run time ('invalid').
     */
    public function preview(Lead $lead, string $action, array $data, ?User $assignee, User $by): string
    {
        $ability = match ($action) {
            'assign' => 'assign',
            'delete' => 'delete',
            default => 'update',
        };

        if (! Gate::forUser($by)->allows($ability, $lead)) {
            return 'forbidden';
        }

        $changes = match ($action) {
            'assign' => $lead->assigned_to !== $assignee?->id,
            'status' => $lead->status !== LeadStatus::from($data['status']),
            'temperature' => $lead->temperature !== LeadTemperature::from($data['temperature']),
            'tags' => $this->tagsWouldChange($lead, $data),
            'delete' => true,
        };

        return $changes ? self::DONE : 'unchanged';
    }

    private function tagsWouldChange(Lead $lead, array $data): bool
    {
        $current = LeadTags::of($lead);
        $remove = LeadTags::normalise($data['remove_tags'] ?? []);
        $kept = array_values(array_filter($current, fn ($t) => ! LeadTags::has($remove, $t)));
        $next = array_slice(LeadTags::normalise([...$kept, ...($data['add_tags'] ?? [])]), 0, LeadTags::MAX_PER_LEAD);

        return LeadTags::normalise($current) !== $next;
    }

    private function assignOne(Lead $lead, ?User $assignee, User $by): bool
    {
        if ($lead->assigned_to === $assignee?->id) {
            return false;
        }

        $this->assignment->assign($lead, $assignee, $by);

        return true;
    }

    private function statusOne(Lead $lead, array $data, User $by): bool
    {
        $new = LeadStatus::from($data['status']);

        if ($lead->status === $new) {
            return false;
        }

        $this->stages->change($lead, $new, $by, [
            'lost_reason_id' => $data['lost_reason_id'] ?? null,
            'lost_note' => $data['lost_note'] ?? null,
        ]);

        return true;
    }

    private function temperatureOne(Lead $lead, LeadTemperature $to, User $by): bool
    {
        $previous = $lead->temperature;

        if ($previous === $to) {
            return false;
        }

        $lead->temperature = $to;
        $lead->save();

        $this->activities->log($lead, ActivityType::TemperatureChanged, $by, null, ['from' => $previous?->value, 'to' => $to->value]);

        return true;
    }

    private function tagsOne(Lead $lead, array $data, User $by): bool
    {
        $current = LeadTags::of($lead);
        $remove = LeadTags::normalise($data['remove_tags'] ?? []);

        $kept = array_values(array_filter($current, fn ($t) => ! LeadTags::has($remove, $t)));
        $next = LeadTags::normalise([...$kept, ...($data['add_tags'] ?? [])]);

        // A lead already at the ceiling keeps what it has: the new tag is the one left out.
        $next = array_slice($next, 0, LeadTags::MAX_PER_LEAD);

        $result = $this->tags->set($lead, $next, $by, ['via' => 'bulk']);

        return $result['added'] !== [] || $result['removed'] !== [];
    }

    private function deleteOne(Lead $lead, User $by): bool
    {
        $lead->delete(); // soft delete, as on the lead page — nothing is destroyed
        $this->audit->log('lead.deleted', $by, $lead, ['via' => 'bulk']);

        return true;
    }
}
