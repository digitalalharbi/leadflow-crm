<?php

namespace App\Domain\Leads;

use App\Models\Lead;
use App\Models\TenantSetting;
use Illuminate\Http\Request;

/**
 * The first-contact clock a lead card and the lead screen draw as a ring: the workspace's target, the minutes since
 * the lead arrived, and whether the target has passed. It follows LeadCounters `awaiting_contact` (new, never
 * contacted, not imported history), so a ring that reads "late" is a lead the "first contact overdue" list holds.
 * Null once somebody has reached the lead: there is no clock to show.
 */
final class FirstContactClock
{
    /** @return array{target_minutes:int,elapsed_minutes:int,breached:bool}|null */
    public static function for(Lead $lead, Request $request): ?array
    {
        // One tenant, one target: read once per request, and always (a direct read, never the lazy `tenant->settings`
        // relation), so what a lead costs does not depend on whether its own clock is running.
        $target = $request->attributes->get('first_contact_target')
            ?? tap((int) (TenantSetting::query()->value('first_contact_target_minutes') ?: LeadCounters::DEFAULT_TARGET_MINUTES),
                fn ($minutes) => $request->attributes->set('first_contact_target', $minutes));

        if ($lead->status?->value !== 'new' || $lead->first_contact_at !== null || $lead->history_imported_at !== null || $lead->created_at === null) {
            return null;
        }

        $elapsed = max(0, (int) $lead->created_at->diffInMinutes(now(), true));

        return ['target_minutes' => $target, 'elapsed_minutes' => $elapsed, 'breached' => $elapsed > $target];
    }
}
