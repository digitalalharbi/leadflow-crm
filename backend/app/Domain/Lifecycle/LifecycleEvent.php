<?php

namespace App\Domain\Lifecycle;

/**
 * The one vocabulary of what happens to a lead on its way from an advert to revenue.
 *
 * Every lane (automation, work queue, visits, reports, outcome feedback) names an event by this enum and
 * nothing else: a rule trigger, a timeline row, a report counter and a webhook speak the same word.
 *
 * `wire()` is the stable name stored and sent (`lead.accepted`); `legacy()` is the name the code base used
 * before this contract existed (`lead.created`), so nothing already stored or already matched by a rule
 * is orphaned. `fromWire()` reads either spelling.
 *
 * Adding a case is additive. Renaming a wire name is a breaking change to stored rules and webhooks: don't.
 */
enum LifecycleEvent: string
{
    case LeadAccepted = 'lead.accepted';
    case LeadAssigned = 'lead.assigned';
    case ContactAttempted = 'lead.contact_attempted';
    case ReplyReceived = 'lead.reply_received';
    case QualificationChanged = 'lead.qualification_changed';
    case StageChanged = 'lead.stage_changed';
    case AppointmentCreated = 'appointment.created';
    case AppointmentConfirmed = 'appointment.confirmed';
    case AppointmentCompleted = 'appointment.completed';
    case FollowupDue = 'followup.due';
    case SlaBreached = 'lead.sla_breached';
    case DealWon = 'deal.won';
    case DealLost = 'deal.lost';
    case ConsentRevoked = 'consent.revoked';

    /** The name the code base used before the contract, where there is one. Several old names may map to one case. */
    private const LEGACY = [
        'lead.created' => self::LeadAccepted,
        'lead.replied' => self::ReplyReceived,
        'lead.call_completed' => self::ContactAttempted,
        'lead.qualified' => self::QualificationChanged,
        'lead.appointment_created' => self::AppointmentCreated,
        'lead.task_due' => self::FollowupDue,
        'lead.task_overdue' => self::FollowupDue,
        'lead.won' => self::DealWon,
        'lead.sale_completed' => self::DealWon,
        'lead.lost' => self::DealLost,
    ];

    /** The name stored and sent. */
    public function wire(): string
    {
        return $this->value;
    }

    /** The name today's events and rules still carry, or the wire name when it never had another. */
    public function legacy(): string
    {
        return array_search($this, self::LEGACY, true) ?: $this->value;
    }

    /** @return list<string> every spelling this event has ever had, wire name first */
    public function spellings(): array
    {
        return array_values(array_unique([$this->value, ...array_keys(array_filter(self::LEGACY, fn (self $e) => $e === $this))]));
    }

    /** Reads either the wire name or an older one; null for a name that is not in the vocabulary. */
    public static function fromWire(?string $name): ?self
    {
        if ($name === null || $name === '') {
            return null;
        }

        return self::tryFrom($name) ?? (self::LEGACY[$name] ?? null);
    }

    /** What the event is about, so a screen or a report can group without parsing the name. */
    public function subject(): string
    {
        return match ($this) {
            self::AppointmentCreated, self::AppointmentConfirmed, self::AppointmentCompleted => 'appointment',
            self::FollowupDue => 'followup',
            self::DealWon, self::DealLost => 'deal',
            self::ConsentRevoked => 'consent',
            default => 'lead',
        };
    }

    /** Events that close the opportunity: nothing after them is a follow-up. */
    public function isTerminal(): bool
    {
        return in_array($this, [self::DealWon, self::DealLost], true);
    }

    /** Events a person caused, as opposed to ones the clock or a customer caused. A rule must never read these as human contact. */
    public function isHumanAction(): bool
    {
        return in_array($this, [self::ContactAttempted, self::AppointmentConfirmed, self::AppointmentCompleted], true);
    }

    /** @return list<string> */
    public static function wireNames(): array
    {
        return array_map(fn (self $e) => $e->value, self::cases());
    }
}
