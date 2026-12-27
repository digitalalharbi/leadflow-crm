<?php

namespace App\Domain\Notifications;

use App\Domain\Access\Permissions;
use App\Domain\Automation\Thresholds;
use App\Domain\Leads\NextBestAction;
use App\Domain\Messaging\DeliveryWatch;
use App\Enums\Platform;
use App\Models\Anomaly;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ImportantNotification;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The alerts that are worth a person's attention — and only those.
 *
 * Each is sent once per thing (see AlertGate), to the person who can act:
 * the lead's owner, or the managers when it has none. Never to everybody.
 */
class ImportantAlerts
{
    /** Called after every lead save; cheap unless something relevant changed. */
    public static function leadSaved(Lead $lead): void
    {
        try {
            if ($lead->wasChanged('appointment_interest') && $lead->appointment_interest && ! $lead->status?->isClosed()) {
                self::appointmentRequested($lead);
            }

            // The score put them in the hottest band: somebody should call now.
            if ($lead->wasChanged('temperature') && $lead->temperature?->value === 'hot' && ! $lead->status?->isClosed()) {
                self::hotLead($lead);
            }

            if (($lead->wasRecentlyCreated || $lead->wasChanged(['budget_max', 'project_id'])) && ! $lead->status?->isClosed()) {
                self::highValue($lead);
            }
        } catch (\Throwable $e) {
            // An alert never breaks the save that caused it.
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /** What the interest engine concluded: a lead became interested, reached "hot" or asked to reserve. Once per lead each. */
    public static function interestChanged(Lead $lead, string $to): void
    {
        try {
            if ($lead->status?->isClosed()) {
                return;
            }

            match ($to) {
                'interested' => self::interestedLead($lead),
                'hot' => self::hotLead($lead),
                'reservation_ready' => self::reservationIntent($lead),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    public static function hotLead(Lead $lead): void
    {
        // Told once; the episode stays open until somebody reaches the lead (the sweep says it once more, louder).
        if (AlertLedger::raise("hot_lead:{$lead->id}", 525600, 525600) !== AlertLedger::NOTIFY) {
            return;
        }

        self::fromTemplate('hot_lead', self::recipients($lead), self::leadVariables($lead), $lead->uuid, null);
    }

    /** The customer showed they are coming toward us: the owner should be the next voice they hear. Once per lead. */
    public static function interestedLead(Lead $lead): void
    {
        if (! AlertGate::once("interested_lead:{$lead->id}")) {
            return;
        }

        self::fromTemplate('interested_lead', self::recipients($lead), self::leadVariables($lead) + ['suggestion' => self::suggestion($lead)], $lead->uuid, null);
    }

    /**
     * A lead has arrived and nobody owns it, so nobody has been told: the managers are, once. A lead that
     * has an owner is told to that owner by the assignment itself, and the rest of the floor never hears.
     */
    public static function newLeadWithoutAnOwner(Lead $lead): void
    {
        try {
            if ($lead->assigned_to !== null || $lead->status?->isClosed()) {
                return;
            }

            // Told once; the episode stays open until somebody owns the lead (`leadOwned`), and the sweep reminds the
            // managers once more if it is still open a day later.
            if (AlertLedger::raise("new_lead:{$lead->id}", 525600, 1440) === AlertLedger::QUIET) {
                return;
            }

            self::fromTemplate('new_lead_unowned', self::managers($lead->tenant_id, $lead), self::leadVariables($lead), $lead->uuid, null);
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /** A lead gained an owner (or closed): its "nobody owns this" episode closes. */
    public static function leadOwned(Lead $lead): void
    {
        try {
            if (($lead->assigned_to !== null || $lead->status?->isClosed()) && AlertLedger::isOpen("new_lead:{$lead->id}")) {
                AlertLedger::recover("new_lead:{$lead->id}");
            }
        } catch (\Throwable $e) {
            Log::warning('important_alert_recovery_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The customer wrote back: the owner (or the managers when nobody owns the lead) hears it, once per half hour
     * per person, with a link that opens that conversation and not just the lead.
     */
    public static function customerReplied(Lead $lead, string $channel): void
    {
        try {
            if (! AlertGate::once("customer_reply:{$lead->id}:".intdiv(now()->getTimestamp(), 1800))) {
                return;
            }

            $view = $channel === 'email' ? 'email' : 'whatsapp';

            self::fromTemplate($channel === 'email' ? 'customer_reply_email' : 'customer_reply_whatsapp', self::recipients($lead), self::leadVariables($lead), $lead->uuid, "/leads/{$lead->uuid}?view={$view}");
            // Open until somebody answers (the sweep tells the managers once if nobody did; an answer closes it).
            AlertLedger::raise("reply:{$lead->id}", 525600, 525600);
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A customer wrote on WhatsApp and the message fits opportunities in more than one project, with nothing to say which: it waits
     * on the "needs assignment" list. The managers hear once per half hour per workspace, not once per message.
     */
    public static function whatsappNeedsAssignment(int $tenantId): void
    {
        try {
            if (! AlertGate::once("wa_needs_assignment:{$tenantId}:".intdiv(now()->getTimestamp(), 1800))) {
                return;
            }

            self::fromTemplate('customer_reply_unassigned', self::managers($tenantId), [], null, '/inbox?view=needs_assignment');
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['tenant' => $tenantId, 'error' => $e->getMessage()]);
        }
    }

    /** An assistant (or a rule) asked to message a customer: it waits in the decisions list for a person's yes. */
    public static function messageNeedsApproval(Lead $lead, string $channel, string $by): void
    {
        try {
            if (! AlertGate::once("message_approval:{$lead->id}:{$channel}:".intdiv(now()->getTimestamp(), 3600))) {
                return;
            }

            self::fromTemplate('message_approval_needed', self::managers($lead->tenant_id, $lead), self::leadVariables($lead) + ['by' => $by], $lead->uuid, '/automation?tab=history');
            // Open until it is decided (the sweep says it once more to the managers; a decision closes it).
            AlertLedger::raise("approval:{$lead->id}:{$channel}", 525600, 525600);
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /** What the system would do next with this lead, and why — a sentence, so the alert is also an instruction. */
    private static function suggestion(Lead $lead): string
    {
        try {
            $next = app(NextBestAction::class)->for($lead);
            $reason = trim((string) ($next['reason'] ?? ''));

            return $reason === '' ? '' : " الخطوة المقترحة: {$reason}";
        } catch (\Throwable) {
            return '';
        }
    }

    /** " — مشروع X · عبر ميتا": which project and where the customer came from, for every alert about a lead. */
    public static function about(Lead $lead, ?string $locale = null): string
    {
        $project = $lead->project_id ? ($lead->project?->name ?? Project::withoutGlobalScopes()->whereKey($lead->project_id)->value('name')) : null;
        $platform = $lead->platform ? Platform::labelFor((string) ($lead->platform instanceof \BackedEnum ? $lead->platform->value : $lead->platform)) : null;
        // A project already named "مشروع …" is not called "مشروع مشروع …".
        $project = $project !== null ? preg_replace('/^مشروع\s+/u', '', $project) : null;
        $en = $locale === 'en';
        $parts = array_filter([$project ? ($en ? "Project {$project}" : "مشروع {$project}") : null, $platform ? ($en ? "via {$platform}" : "عبر {$platform}") : null]);

        return $parts === [] ? '' : ' — '.implode(' · ', $parts);
    }

    public static function reservationIntent(Lead $lead): void
    {
        if (! AlertGate::once("reservation_intent:{$lead->id}")) {
            return;
        }

        self::fromTemplate('reservation_intent', self::recipients($lead), self::leadVariables($lead), $lead->uuid, null);
    }

    /**
     * Interested leads nobody answered in time, as one line to the managers: the number is LeadCounters' `interest_late`,
     * the very list the link opens. Told once an episode (and louder after a day); closed when the list is empty.
     */
    public static function replyOverdueBacklog(int $count): void
    {
        if ($count <= 0) {
            AlertLedger::recover('reply_overdue_backlog');

            return;
        }

        if (AlertLedger::raise('reply_overdue_backlog', 240, 1440) === AlertLedger::QUIET) {
            return;
        }

        self::fromTemplate('reply_overdue_backlog', self::managers(), ['count' => $count], null, '/leads?view=interest_late');
    }

    /** A connected platform that has stopped delivering or reporting: once per platform per day, to the managers. */
    public static function trackingFailure(string $platform, string $label, string $why): void
    {
        // Once a day while it lasts (as before); once more, louder, after two days; closed by `trackingRecovered`.
        if (AlertLedger::raise("tracking:{$platform}", 1440, 2880) === AlertLedger::QUIET) {
            return;
        }

        self::fromTemplate('tracking_failure', self::managers(), ['label' => $label, 'why' => $why], null, '/tracking');
    }

    /** The platform's tracking is healthy again: the episode closes, and a new failure is told at once. */
    public static function trackingRecovered(string $platform): bool
    {
        return AlertLedger::recover("tracking:{$platform}");
    }

    /**
     * Anomaly episodes whose finding was not recorded yesterday or today are over. The detector (M9) still decides what
     * is anomalous; this only closes the alert so that a return is told again.
     */
    public static function closeQuietAnomalies(): int
    {
        $closed = 0;

        foreach (AlertLedger::openKeys('budget_anomaly:', 500) as $key) {
            [$kind, $subject] = array_pad(explode(':', substr($key, strlen('budget_anomaly:')), 2), 2, '');

            if (! Anomaly::query()->where('kind', $kind)->where('subject', $subject)->where('detected_on', '>=', now()->subDay()->toDateString())->exists()) {
                $closed += AlertLedger::recover($key) ? 1 : 0;
            }
        }

        return $closed;
    }

    /** Something about spend or results moved far outside its normal range. One per kind of anomaly per day. */
    public static function budgetAnomaly(string $key, string $title, string $body, ?string $link = '/campaigns', ?string $bodyWithoutMoney = null): void
    {
        if (AlertLedger::raise("budget_anomaly:{$key}", 1440, 2880) === AlertLedger::QUIET) {
            return;
        }

        // A manager the workspace took spend from is told the same thing without the figure.
        [$sees, $blind] = self::managers()->partition(fn (User $user) => Permissions::has($user, 'spend.view'));

        self::send($sees, new ImportantNotification('budget_anomaly', $title, $body, null, $link, 'warning'));
        self::send($blind, new ImportantNotification('budget_anomaly', $title, $bodyWithoutMoney ?? $body, null, $link, 'warning'));
    }

    public static function appointmentRequested(Lead $lead): void
    {
        if (! AlertGate::once("appointment_requested:{$lead->id}")) {
            return;
        }

        self::fromTemplate('appointment_requested', self::recipients($lead), self::leadVariables($lead), $lead->uuid, null);
    }

    public static function highValue(Lead $lead): void
    {
        $value = (float) ($lead->budget_max ?? ($lead->project_id ? Project::withoutGlobalScopes()->whereKey($lead->project_id)->value('starting_price') : 0));
        // The line is the workspace's, or the project's own.
        $from = Thresholds::forLead($lead, 'high_value_from');

        if ($value < $from || ! AlertGate::once("high_value:{$lead->id}")) {
            return;
        }

        self::fromTemplate('high_value_lead', self::recipients($lead), self::leadVariables($lead) + ['from' => number_format($from)], $lead->uuid, null);
    }

    /** One per rule per day: a rule that fails on forty leads is one message, not forty. */
    public static function automationFailed(?int $ruleId, ?string $ruleName, ?string $why): void
    {
        if (! AlertGate::once('automation_failed:'.($ruleId ?? $ruleName ?? 'unknown').':'.now()->toDateString())) {
            return;
        }

        // The link opens that rule's own history (the failed steps are in it), not the whole automation screen.
        $ruleUuid = $ruleId ? AutomationRule::query()->whereKey($ruleId)->value('uuid') : null;

        self::fromTemplate('automation_failed', self::managers(), [
            'rule_prefix' => fn (string $locale) => $ruleName ? ($locale === 'en' ? "Rule “{$ruleName}”: " : "القاعدة «{$ruleName}»: ") : '',
            'why' => fn (string $locale) => $why ?? ($locale === 'en' ? 'No action was carried out.' : 'لم يُنفَّذ إجراء.'),
        ], null, $ruleUuid ? '/automation?tab=history&rule='.$ruleUuid : '/automation');
    }

    /** An agent the workspace wrote failed and its retries are spent: one message per agent per day, to the managers. */
    public static function agentFailed(string $agentId, string $agentName, ?string $why): void
    {
        if (! AlertGate::once('agent_failed:'.$agentId.':'.now()->toDateString())) {
            return;
        }

        self::fromTemplate('agent_failed', self::managers(), [
            'agent_name' => $agentName,
            'why' => fn (string $locale) => $why ? mb_substr($why, 0, 160) : ($locale === 'en' ? 'The run did not finish.' : 'لم يكتمل التشغيل.'),
        ], null, '/agents');
    }

    /** A template about a lead, in each person's own language: its owner, and the people above them when asked. */
    public static function aboutLead(string $template, Lead $lead, array $variables = [], bool $andManagers = false): void
    {
        try {
            $people = self::recipients($lead);

            if ($andManagers) {
                $people = $people->concat(self::managers($lead->tenant_id, $lead))->unique('id')->values();
            }

            self::fromTemplate($template, $people, ['lead_name' => $lead->full_name] + $variables, $lead->uuid, null);
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['lead' => $lead->id, 'template' => $template, 'error' => $e->getMessage()]);
        }
    }

    public static function aboutTask(string $template, Task $task): void
    {
        try {
            $owner = User::query()->where('is_active', true)->whereKey($task->assigned_to)->get();
            self::fromTemplate($template, $owner, ['task_title' => $task->title], $task->lead?->uuid, '/tasks');
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['task' => $task->id, 'template' => $template, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Something a company depends on stopped working. Once a day per thing, to the people who can fix it, and never in the
     * way of the failure being handled: this is called from the failure paths themselves.
     */
    public static function integrationFailure(int $tenantId, string $template, string $thing, array $variables = []): void
    {
        try {
            $tenant = Tenant::query()->find($tenantId);

            if ($tenant === null) {
                return;
            }

            app(TenantContext::class)->withTenant($tenant, function () use ($template, $thing, $variables, $tenantId) {
                // A problem that lasts is told, left alone for a day, then said again; it is closed when it recovers.
                if (AlertLedger::raise("integration:{$template}:{$thing}", cooldownMinutes: 1440, escalateAfterMinutes: 4320) !== AlertLedger::QUIET) {
                    self::fromTemplate($template, self::managers($tenantId)->filter(fn (User $user) => $user->isAdmin())->values(), $variables, null, '/integrations');
                }
            });
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['template' => $template, 'error' => $e->getMessage()]);
        }
    }

    /** The thing that failed works again: its alert is closed, so a new failure is news. True when one was open. */
    public static function integrationRecovered(int $tenantId, string $template, string $thing): bool
    {
        try {
            $tenant = Tenant::query()->find($tenantId);

            return $tenant !== null && app(TenantContext::class)->withTenant($tenant, fn () => AlertLedger::recover("integration:{$template}:{$thing}"));
        } catch (\Throwable $e) {
            Log::warning('important_alert_recovery_failed', ['template' => $template, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Messages are failing for one cause on one channel. Once per cause per channel per workspace day, to the managers,
     * each in their own language. True when this call was the one that raised it.
     */
    public static function deliveryFailing(int $tenantId, string $channel, string $group, int $count): bool
    {
        try {
            $tenant = Tenant::query()->find($tenantId);

            if ($tenant === null) {
                return false;
            }

            return (bool) app(TenantContext::class)->withTenant($tenant, function () use ($tenantId, $channel, $group, $count) {
                // Once a day while it lasts (the same rhythm as before), once more, louder, when a day and a half has
                // passed and nobody fixed it; closed by `deliveryRecovered` when the failures stop.
                $verdict = AlertLedger::raise("delivery:{$channel}:{$group}", 1440, 2880);

                if ($verdict === AlertLedger::QUIET) {
                    return false;
                }

                foreach (self::managers($tenantId)->filter(fn (User $u) => $u->is_active) as $person) {
                    $lang = ($person->locale ?? 'ar') === 'en' ? 'en' : 'ar';
                    $copy = NotificationTemplates::render('delivery_failing', $person->locale, [
                        'channel_name' => DeliveryWatch::channelName($channel, $lang),
                        'reason_name' => DeliveryWatch::reasonName($group, $lang),
                        'count' => (string) $count,
                    ]);

                    if ($copy !== null) {
                        $person->notify(new ImportantNotification($copy['kind'], $copy['title'], $copy['body'], null, '/emails?tab=delivery', $copy['severity']));
                    }
                }

                return true;
            });
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['template' => 'delivery_failing', 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** The failures of one cause on one channel stopped: the episode closes, and its return will be told again. */
    public static function deliveryRecovered(int $tenantId, string $channel, string $group): bool
    {
        try {
            $tenant = Tenant::query()->find($tenantId);

            return $tenant !== null && app(TenantContext::class)->withTenant($tenant, fn () => AlertLedger::recover("delivery:{$channel}:{$group}"));
        } catch (\Throwable $e) {
            Log::warning('important_alert_recovery_failed', ['template' => 'delivery_failing', 'error' => $e->getMessage()]);

            return false;
        }
    }

    public static function fromTemplate(string $template, Collection $people, array $variables, ?string $leadUuid, ?string $link): void
    {
        foreach ($people as $person) {
            // A variable that depends on the reader's language is given as a function of it.
            $mine = array_map(fn ($value) => $value instanceof \Closure ? $value($person->locale === 'en' ? 'en' : 'ar') : $value, $variables);
            $copy = NotificationTemplates::render($template, $person->locale, $mine);

            if ($copy !== null) {
                $person->notify(new ImportantNotification($copy['kind'], $copy['title'], $copy['body'], $leadUuid, $link, $copy['severity']));
            }
        }
    }

    /** The lead's name and, in the reader's language, which project and source it came from. */
    private static function leadVariables(Lead $lead): array
    {
        return ['lead_name' => $lead->full_name, 'about' => fn (string $locale) => self::about($lead, $locale)];
    }

    /** @return Collection<int,User> */
    private static function recipients(Lead $lead): Collection
    {
        $owner = $lead->assigned_to ? User::query()->where('tenant_id', $lead->tenant_id)->where('is_active', true)->find($lead->assigned_to) : null;

        return $owner ? collect([$owner]) : self::managers($lead->tenant_id, $lead);
    }

    /**
     * This workspace's managers — the lead's when there is one, otherwise the one in context.
     *
     * @return Collection<int,User>
     */
    /**
     * A rule used up its allowance for the day. Managers hear once per rule per workspace day, with a link to that
     * rule's history; the rest of the day's blocked steps are only written to the history.
     */
    public static function ruleDailyCapReached(AutomationRule $rule, string $day): void
    {
        try {
            if (! AlertGate::once("rule_cap:{$rule->id}:{$day}")) {
                return;
            }

            self::fromTemplate('rule_daily_cap', self::managers($rule->tenant_id), ['rule_name' => $rule->name, 'cap' => $rule->daily_action_cap], null, '/automation?tab=history&rule='.$rule->uuid);
        } catch (\Throwable $e) {
            Log::warning('important_alert_failed', ['rule' => $rule->id, 'error' => $e->getMessage()]);
        }
    }

    private static function managers(?int $tenantId = null, ?Lead $lead = null): Collection
    {
        return User::query()->inWorkspace($tenantId)->managers()->get()
            // Limited to some projects: the news of those only, and none of the whole company's.
            ->filter(fn (User $user) => $lead ? $user->reaches($lead->project_id) : ! $user->isProjectScoped())
            ->values();
    }

    private static function send(Collection $users, ImportantNotification $notification): void
    {
        $users->each(fn (User $user) => $user->notify(clone $notification));
    }
}
