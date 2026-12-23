<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\LeadTags;
use App\Domain\Leads\StageChanger;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\LeadTemperature;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadAssignmentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One action on many leads at once — assign, move stage, set temperature, add or remove tags, delete.
 *
 * Nothing here is a shortcut around the single-lead rules: every lead goes through the same policy, the same
 * stage logic and the same history rows as when it is changed by hand, one by one. A lead the person may not
 * touch, or that is not in their workspace, is reported as skipped — never silently changed, and never confirmed
 * to exist. Losing a lead needs its reason, and deleting needs the person's explicit confirmation.
 */
class LeadBulkController extends Controller
{
    public const MAX = 200;

    public function __construct(
        private StageChanger $stages,
        private LeadAssignmentService $assignment,
        private ActivityLogger $activities,
        private LeadTags $tags,
        private AuditLogger $audit,
    ) {}

    public function __invoke(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $data = $request->validate([
            'action' => ['required', Rule::in(['assign', 'status', 'temperature', 'tags', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'ids.*' => ['uuid', 'distinct'],
            'assigned_to' => ['nullable', 'uuid'],
            'status' => [Rule::requiredIf(fn () => $request->input('action') === 'status'), Rule::in(LeadStatus::values())],
            // A lost lead must say why — in bulk too, or the Lost Reasons report stops meaning anything.
            'lost_reason_id' => [Rule::requiredIf(fn () => $request->input('action') === 'status' && $request->input('status') === LeadStatus::Lost->value), 'nullable', 'uuid'],
            'lost_note' => ['nullable', 'string', 'max:1000'],
            'temperature' => [Rule::requiredIf(fn () => $request->input('action') === 'temperature'), Rule::in(LeadTemperature::values())],
            'add_tags' => ['nullable', 'array', 'max:'.LeadTags::MAX_PER_LEAD],
            'add_tags.*' => ['string', 'max:'.LeadTags::MAX_LENGTH],
            'remove_tags' => ['nullable', 'array', 'max:'.LeadTags::MAX_PER_LEAD],
            'remove_tags.*' => ['string', 'max:'.LeadTags::MAX_LENGTH],
            'confirm' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $action = $data['action'];

        if ($action === 'delete' && ! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => ['Deleting leads needs confirmation.']]);
        }

        if ($action === 'tags' && blank($data['add_tags'] ?? []) && blank($data['remove_tags'] ?? [])) {
            throw ValidationException::withMessages(['add_tags' => ['Name a tag to add or remove.']]);
        }

        $assignee = null;
        if ($action === 'assign' && filled($data['assigned_to'] ?? null)) {
            $assignee = User::where('tenant_id', $user->tenant_id)->where('uuid', $data['assigned_to'])->where('is_active', true)->first();

            if (! $assignee) {
                throw ValidationException::withMessages(['assigned_to' => ['This user is not available.']]);
            }
        }


        $done = [];
        $skipped = [];

        foreach ($data['ids'] as $id) {
            // One lead at a time, as on the lead page. The tenant scope and visibleTo() decide what exists for this
            // person; anything else is "not found", whoever's it is.
            $lead = Lead::query()->visibleTo($user)->where('uuid', $id)->first();

            if (! $lead) {
                $skipped[] = ['id' => $id, 'reason' => 'not_found'];

                continue;
            }

            $ability = match ($action) {
                'assign' => 'assign',
                'delete' => 'delete',
                default => 'update',
            };

            if (! Gate::forUser($user)->allows($ability, $lead)) {
                $skipped[] = ['id' => $id, 'reason' => 'forbidden'];

                continue;
            }

            try {
                $changed = match ($action) {
                    'assign' => $this->assignOne($lead, $assignee, $user),
                    'status' => $this->statusOne($lead, $data, $user),
                    'temperature' => $this->temperatureOne($lead, LeadTemperature::from($data['temperature']), $user),
                    'tags' => $this->tagsOne($lead, $data, $user),
                    'delete' => $this->deleteOne($lead, $user),
                };
            } catch (ValidationException $e) {
                $skipped[] = ['id' => $id, 'reason' => 'invalid'];

                continue;
            }

            $changed ? $done[] = $id : $skipped[] = ['id' => $id, 'reason' => 'unchanged'];
        }

        $this->audit->log('lead.bulk_'.$action, $user, null, [
            'requested' => count($data['ids']), 'done' => count($done), 'skipped' => count($skipped),
        ] + ($action === 'status' ? ['status' => $data['status']] : []));

        return ApiResponse::success([
            'action' => $action,
            'requested' => count($data['ids']),
            'done' => count($done),
            'done_ids' => $done,
            'skipped' => $skipped,
        ]);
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
