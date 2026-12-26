<?php

namespace App\Domain\Sla;

use App\Domain\Leads\InterestSla;
use App\Domain\Notifications\AlertGate;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\ActivityType;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use App\Support\TenantContext;

/**
 * Tells somebody when an interested lead is about to wait too long — and again, louder, when they have.
 *
 * Each step is said once per lead per time the clock started (AlertGate), so a sweep that runs
 * every five minutes does not nag: the owner hears "due soon", then "late"; the managers hear
 * "late" only, and only because the owner has had their chance.
 */
class InterestSlaSweeper
{
    private const LABELS_EN = ['hot' => 'high-interest', 'interested' => 'interested', 'visit_ready' => 'ready-for-a-visit', 'reservation_ready' => 'ready-to-reserve'];

    private const LABELS = ['hot' => 'اهتمام مرتفع', 'interested' => 'مهتم', 'visit_ready' => 'جاهز للزيارة', 'reservation_ready' => 'جاهز للحجز'];

    public function __construct(private TenantContext $context, private ActivityLogger $activities) {}

    /** @return array{due_soon:int, breached:int} */
    public function sweep(Tenant $tenant): array
    {
        $counts = ['due_soon' => 0, 'breached' => 0];
        $this->context->set($tenant);

        $managers = User::query()->inWorkspace($tenant->id)->managers()->get();

        Lead::query()
            ->whereIn('interest_level', array_keys(InterestSla::KEYS))
            ->whereNotNull('assigned_to')
            ->with('assignee')
            ->orderByDesc('interest_level_changed_at')
            ->limit(2000)
            ->get()
            ->each(function (Lead $lead) use (&$counts, $managers) {
                $sla = InterestSla::for($lead);

                if (! $sla || ! in_array($sla['state'], ['due_soon', 'breached'], true)) {
                    return;
                }

                // One alert per lead per start of the clock and per step.
                $key = "interest_sla:{$sla['state']}:{$lead->id}:".strtotime($sla['since']);

                if (! AlertGate::once($key)) {
                    return;
                }

                $label = self::LABELS[$sla['level']];
                $late = $sla['state'] === 'breached';

                if (! $late) {
                    LeadSignal::dispatch($lead, 'lead.sla_warning', ['interest_level' => $sla['level']]);
                }

                $words = fn (string $locale) => $locale === 'en' ? self::LABELS_EN[$sla['level']] : $label;

                if ($lead->assignee !== null) {
                    ImportantAlerts::fromTemplate($late ? 'interest_sla_breached' : 'interest_sla_due_soon', collect([$lead->assignee]), [
                        'label' => $words, 'lead_name' => $lead->full_name, 'target_minutes' => $sla['target_minutes'], 'minutes_left' => $sla['minutes_left'],
                    ], $lead->uuid, null);
                }

                if (! $late) {
                    $counts['due_soon']++;

                    return;
                }

                $counts['breached']++;
                $this->activities->log($lead, ActivityType::NoteAdded, null,
                    "تجاوز مهلة العميل ({$label}): {$sla['target_minutes']} دقيقة",
                    ['by' => 'sla', 'sla' => 'interest_breached', 'level' => $sla['level']]);

                foreach ($managers->reject(fn (User $user) => $user->id === $lead->assigned_to || ! $user->reaches($lead->project_id)) as $manager) {
                    ImportantAlerts::fromTemplate('interest_sla_escalated', collect([$manager]), [
                        'label' => $words, 'lead_name' => $lead->full_name, 'owner_name' => $lead->assignee?->name,
                    ], $lead->uuid, null);
                }

                LeadSignal::dispatch($lead, 'lead.sla_breached', ['interest_level' => $sla['level']]);
            });

        return $counts;
    }
}
