<?php

namespace App\Domain\Sla;

use App\Domain\Automation\ProjectSettings;
use App\Models\Lead;
use App\Models\TenantSetting;
use Illuminate\Support\Carbon;

/**
 * The first-contact deadline of ONE lead: the strictest target that applies to it (workspace, project, source,
 * priority), counted in the workspace's working minutes from the moment the lead arrived.
 *
 * One definition for the clock on a person's day and for the sweep that tells a manager it was missed, so the
 * number a rep races and the moment a manager hears of it are the same moment. Rules only; nothing here calls an
 * AI or a channel. Null for a lead that has been contacted, is imported history, or is not open.
 */
final class FirstContactDeadline
{
    public const DEFAULT_TARGET = 30;

    /**
     * @return ?array{deadline:Carbon, target_minutes:int, minutes_left:int, state:string, basis:string}
     */
    public static function for(Lead $lead, ?TenantSetting $settings, ?Carbon $now = null): ?array
    {
        if ($lead->first_contact_at !== null || $lead->history_imported_at !== null || $lead->created_at === null) {
            return null;
        }

        $now ??= now();
        $workspace = (int) ($settings?->first_contact_target_minutes ?: self::DEFAULT_TARGET);
        $target = ProjectSettings::firstContactTarget($lead, $workspace);
        $hours = BusinessHours::for($settings);
        $deadline = $hours->addMinutes($lead->created_at, $target);

        // Left: working minutes while it is still ahead, working minutes past it (negative) once it is behind.
        $left = $now->lessThan($deadline) ? $hours->minutesBetween($now, $deadline) : -$hours->minutesBetween($deadline, $now);

        return [
            'deadline' => $deadline,
            'target_minutes' => $target,
            'minutes_left' => $left,
            'state' => $left < 0 ? 'breached' : ($left <= max(1, intdiv($target, 4)) ? 'due_soon' : 'ok'),
            'basis' => self::basis($lead, $workspace, $target),
        ];
    }

    /** Why this lead's target is the one it is: 'workspace' | 'project' | 'source' | 'priority'. */
    private static function basis(Lead $lead, int $workspace, int $target): string
    {
        $own = (int) (ProjectSettings::forLead($lead)['sla_minutes'] ?? 0);
        $base = $own > 0 ? $own : $workspace;

        if ($target < $base) {
            return $lead->is_priority && $target === (SlaRules::forTenant((int) $lead->tenant_id)['priority_minutes'] ?? null) ? 'priority' : 'source';
        }

        return $own > 0 ? 'project' : 'workspace';
    }
}
