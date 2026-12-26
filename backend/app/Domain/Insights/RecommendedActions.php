<?php

namespace App\Domain\Insights;

use App\Domain\Access\Permissions;
use App\Domain\Leads\LeadCounters;
use App\Domain\Tracking\PlatformCapabilities;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\Project;
use App\Models\RecommendedAction;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The life of a recommended action: proposed from a signal, approved by a person, carried out by a person, measured.
 *
 * Nothing here performs the action. A kind that sends to a customer, spends money, changes access or deletes is
 * `sensitive`: only an admin or a manager can approve it, and approving records the decision, it does not do the thing.
 * The measure is one `LeadCounters` rule counted over the workspace's leads (the tenant scope applies), so the figure
 * is the length of the list that rule opens.
 */
final class RecommendedActions
{
    /** action → does it send to a customer, spend money, change access or delete? */
    public const ACTIONS = [
        'assign_leads' => false, 'follow_up' => false, 'review_source' => false, 'fix_tracking' => false,
        'send_message' => true, 'pause_campaign' => true, 'shift_budget' => true, 'change_access' => true, 'delete_data' => true,
        'retry_sync' => false, 'reconnect_channel' => true, 'fix_channel' => false,
    ];

    /** What an action can be about, and the lead column that says so: the source (platform), one campaign, one ad. */
    public const SCOPES = ['source' => 'leads.platform', 'campaign' => 'leads.campaign_id', 'ad' => 'leads.ad_id'];

    /** Actions about a connected channel: handled by whoever may edit integrations, not by the lead-work gate. */
    public const CHANNEL_ACTIONS = ['retry_sync', 'reconnect_channel', 'fix_channel'];

    /** May this person see and handle this kind of action? */
    public static function mayHandle(User $user, string $action): bool
    {
        if (in_array($action, self::CHANNEL_ACTIONS, true)) {
            return Permissions::has($user, 'integrations.edit');
        }

        return $user->seesAllLeads() && ! $user->isExternal();
    }

    /** Rules where fewer is better; for the others the direction depends on the question, so no verdict is drawn. */
    public const LOWER_IS_BETTER = [
        'awaiting_contact', 'uncontacted', 'overdue', 'needs_follow_up', 'needs_human', 'unassigned', 'reply_waiting', 'no_reply',
        'no_reply_48h', 'stalled', 'hot_unassigned', 'wrong_fit', 'attention', 'unattempted',
    ];

    public const SIGNALS = ['anomaly', 'insight', 'recommendation', 'agent'];

    /** @param  array<string,mixed>  $in */
    public function propose(User $by, array $in): RecommendedAction
    {
        $fail = fn (string $field, string $why) => throw ValidationException::withMessages([$field => $why]);

        if (! in_array($in['signal_kind'] ?? null, self::SIGNALS, true)) {
            $fail('signal_kind', 'unknown signal');
        }
        if (! array_key_exists($in['action'] ?? '', self::ACTIONS)) {
            $fail('action', 'unknown action');
        }
        if (isset($in['metric']) && ! in_array($in['metric'], LeadCounters::KEYS, true)) {
            $fail('metric', 'the metric must be a lead rule');
        }
        if (isset($in['owner_role']) && ! in_array($in['owner_role'], Role::tenantRoles(), true)) {
            $fail('owner_role', 'unknown role');
        }
        if (isset($in['owner_user_id']) && ! User::query()->where('id', $in['owner_user_id'])->where('tenant_id', $by->tenant_id)->where('is_active', true)->exists()) {
            $fail('owner_user_id', 'not a person of this workspace');
        }

        if (isset($in['scope_kind']) && (! in_array($in['scope_kind'], array_keys(self::SCOPES), true) || blank($in['scope_ref'] ?? null))) {
            $fail('scope_kind', 'scope_kind must be source, campaign or ad, with a scope_ref');
        }
        if (isset($in['project_id']) && ! Project::query()->where('id', $in['project_id'])->exists()) {
            $fail('project_id', 'not a project of this workspace');
        }

        return RecommendedAction::create([
            'project_id' => $in['project_id'] ?? null, 'scope_kind' => $in['scope_kind'] ?? null, 'scope_ref' => isset($in['scope_kind']) ? (string) $in['scope_ref'] : null, 'signal_kind' => $in['signal_kind'], 'signal_ref' => $in['signal_ref'] ?? null, 'reason' => (string) $in['reason'],
            'action' => $in['action'], 'sensitive' => self::ACTIONS[$in['action']], 'owner_role' => $in['owner_role'] ?? null,
            'owner_user_id' => $in['owner_user_id'] ?? null, 'metric' => $in['metric'] ?? null, 'status' => RecommendedAction::PROPOSED,
            'proposed_by_user_id' => $by->id,
        ]);
    }

    public function approve(User $by, RecommendedAction $a): RecommendedAction
    {
        $this->require($a, RecommendedAction::PROPOSED);

        if ($a->sensitive && (! ($by->isAdmin() || $by->isManager()) || ! self::mayHandle($by, $a->action))) {
            throw ValidationException::withMessages(['action' => 'a sensitive action waits for an admin or a manager']);
        }

        $a->forceFill(['status' => RecommendedAction::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'baseline' => $a->metric === null ? null : $this->count($a->metric, $a->project_id, $a->scope_kind, $a->scope_ref), 'baseline_at' => now()])->save();

        return $a;
    }

    public function execute(User $by, RecommendedAction $a): RecommendedAction
    {
        $this->require($a, RecommendedAction::APPROVED);
        $a->forceFill(['status' => RecommendedAction::EXECUTED, 'executed_by' => $by->id, 'executed_at' => now()])->save();

        return $a;
    }

    public function dismiss(User $by, RecommendedAction $a): RecommendedAction
    {
        $this->require($a, RecommendedAction::PROPOSED);
        $a->forceFill(['status' => RecommendedAction::DISMISSED, 'decided_by' => $by->id, 'decided_at' => now()])->save();

        return $a;
    }

    /** Count the metric again after the action was carried out. @return array{baseline:?int, after:?int, delta:?int, improved:?bool} */
    public function measure(RecommendedAction $a): array
    {
        $this->require($a, RecommendedAction::EXECUTED);
        if ($a->metric === null) {
            $a->forceFill(['measured_at' => now()])->save();

            return ['baseline' => null, 'after' => null, 'delta' => null, 'improved' => null];
        }

        $after = $this->count($a->metric, $a->project_id, $a->scope_kind, $a->scope_ref);
        $a->forceFill(['after' => $after, 'measured_at' => now()])->save();
        $delta = $a->baseline === null ? null : $after - $a->baseline;

        return ['baseline' => $a->baseline, 'after' => $after, 'delta' => $delta, 'improved' => self::improved($a->refresh())];
    }

    /** Did the figure move the right way? null when it was not measured, or the metric has no stated "better" direction. */
    public static function improved(RecommendedAction $a): ?bool
    {
        if ($a->baseline === null || $a->after === null || $a->metric === null || ! in_array($a->metric, self::LOWER_IS_BETTER, true) || $a->after === $a->baseline) {
            return null;
        }

        return $a->after < $a->baseline;
    }

    /** The metric over the workspace's leads, or over one project's when the action is about a project (the tenant scope applies either way). */
    private function count(string $metric, ?int $projectId = null, ?string $scopeKind = null, ?string $scopeRef = null): int
    {
        $column = self::SCOPES[$scopeKind] ?? null;

        return LeadCounters::tally(Lead::query()
            ->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId))
            ->when($column && $scopeRef !== null, fn ($q) => match ($scopeKind) {
                // A source is a platform family: snap and snapchat are one source, so every spelling of it is counted.
                'source' => $q->whereIn($column, PlatformCapabilities::valuesOf(PlatformCapabilities::sourceOf($scopeRef) ?? $scopeRef) ?: [$scopeRef]),
                // A campaign or an ad is reached the way the marketing screens reach it (the lead's link to the synced row) and the way
                // the leads list filters it (the platform's own id on the lead), so the number is never smaller than the list it names.
                'campaign' => $q->where(fn ($w) => $w->where('leads.campaign_id', $scopeRef)->orWhereIn('leads.campaign_ref_id', Campaign::query()->where('external_id', $scopeRef)->select('id'))),
                'ad' => $q->where(fn ($w) => $w->where('leads.ad_id', $scopeRef)->orWhereIn('leads.ad_ref_id', Ad::query()->where('external_id', $scopeRef)->select('id'))),
                default => $q,
            }), [$metric])[$metric];
    }

    private function require(RecommendedAction $a, string $status): void
    {
        if ($a->status !== $status) {
            throw ValidationException::withMessages(['status' => "the action is {$a->status}, not {$status}"]);
        }
    }
}
