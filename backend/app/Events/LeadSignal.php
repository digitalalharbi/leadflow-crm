<?php

namespace App\Events;

use App\Models\Lead;
use App\Models\User;

/**
 * Something happened to a lead that a rule may want to act on — an email was
 * opened, the brochure was opened, a call ended, the customer went quiet — and
 * that needs no class of its own. The name is the trigger a rule listens for.
 */
class LeadSignal extends LeadEvent
{
    public const NAMES = [
        'lead.email_opened', 'lead.email_clicked', 'lead.file_opened', 'lead.no_reply',
        'lead.score_changed', 'lead.appointment_created', 'lead.call_completed',
        'lead.re_engaged', 'lead.sla_breached', 'lead.interest_changed', 'lead.reservation_created',
        'lead.updated', 'lead.sla_warning', 'lead.appointment_updated', 'lead.visit_completed', 'lead.no_show',
        'lead.reservation_updated', 'lead.reservation_expiring', 'lead.reservation_cancelled', 'lead.sale_completed',
        'lead.task_due', 'lead.task_overdue', 'lead.schedule',
        // The customer stopped a channel: every follow-up of the lead must end.
        'lead.consent_revoked',
    ];

    public function __construct(Lead $lead, public readonly string $signal, array $context = [], ?User $actor = null)
    {
        parent::__construct($lead, $actor, $context);
    }

    public function name(): string
    {
        return $this->signal;
    }
}
