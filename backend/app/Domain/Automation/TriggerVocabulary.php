<?php

namespace App\Domain\Automation;

/**
 * The names the product speaks in ("a lead was accepted", "a reply arrived") and the trigger each one is on the
 * rules engine.
 *
 * One list behind one interface, so the pipeline's event model (lane B of the lead-to-revenue program) and the
 * rule designer say the same thing without either knowing the other's class names. A name that has no trigger
 * yet says so (`available() === false`) instead of quietly never firing.
 *
 * `trigger` is the primary string a rule stores; `aliases` also reach the same moment (a rule written on an alias
 * keeps working). `label` is what the designer shows.
 */
final class TriggerVocabulary
{
    /** @var array<string,array{trigger:string, aliases:list<string>, label:string}> */
    private const EVENTS = [
        'LeadAccepted' => ['trigger' => 'lead.created', 'aliases' => [], 'label' => 'وصل عميل جديد'],
        'LeadAssigned' => ['trigger' => 'lead.assigned', 'aliases' => [], 'label' => 'تعيّن مسؤول'],
        'ContactAttempted' => ['trigger' => 'lead.outcome_recorded', 'aliases' => ['lead.call_completed'], 'label' => 'سُجّلت محاولة تواصل'],
        'ReplyReceived' => ['trigger' => 'lead.replied', 'aliases' => [], 'label' => 'ردّ العميل'],
        'QualificationChanged' => ['trigger' => 'lead.qualification_changed', 'aliases' => ['lead.qualified'], 'label' => 'تغيّر التأهيل'],
        'StageChanged' => ['trigger' => 'lead.stage_changed', 'aliases' => [], 'label' => 'تغيّرت المرحلة'],
        'AppointmentCreated' => ['trigger' => 'lead.appointment_created', 'aliases' => [], 'label' => 'حُجز موعد'],
        'AppointmentConfirmed' => ['trigger' => 'lead.appointment_updated', 'aliases' => [], 'label' => 'تحدّث الموعد'],
        'AppointmentCompleted' => ['trigger' => 'lead.visit_completed', 'aliases' => [], 'label' => 'تمّت الزيارة'],
        'FollowupDue' => ['trigger' => 'lead.followup_due', 'aliases' => ['lead.task_due', 'lead.task_overdue'], 'label' => 'حان موعد متابعة'],
        'SlaBreached' => ['trigger' => 'lead.sla_breached', 'aliases' => [], 'label' => 'تجاوز مهلة المتابعة'],
        'DealWon' => ['trigger' => 'lead.won', 'aliases' => ['lead.sale_completed'], 'label' => 'صفقة ناجحة'],
        'DealLost' => ['trigger' => 'lead.lost', 'aliases' => [], 'label' => 'صفقة مفقودة'],
        'ContactExhausted' => ['trigger' => 'lead.contact_exhausted', 'aliases' => [], 'label' => 'انتهت محاولات التواصل بلا رد'],
        'ConsentRevoked' => ['trigger' => 'lead.consent_revoked', 'aliases' => [], 'label' => 'سحب العميل موافقته'],
    ];

    /** The triggers that did not exist before the vocabulary, with their own signals. */
    public const NEW_TRIGGERS = ['lead.qualification_changed', 'lead.consent_revoked', 'lead.followup_due', 'lead.contact_exhausted'];

    /** @return list<array{event:string, trigger:string, aliases:list<string>, label:string}> */
    public static function all(): array
    {
        $out = [];

        foreach (self::EVENTS as $event => $row) {
            $out[] = ['event' => $event] + $row;
        }

        return $out;
    }

    /** The trigger a vocabulary name stands for, or null for a name we do not have. */
    public static function triggerFor(string $event): ?string
    {
        return self::EVENTS[$event]['trigger'] ?? null;
    }

    /** The vocabulary name a stored trigger belongs to (primary or alias), or null. */
    public static function eventFor(string $trigger): ?string
    {
        foreach (self::EVENTS as $event => $row) {
            if ($row['trigger'] === $trigger || in_array($trigger, $row['aliases'], true)) {
                return $event;
            }
        }

        return null;
    }

    /** Every trigger string the vocabulary uses, so a validator can accept exactly them. */
    public static function triggers(): array
    {
        $all = [];

        foreach (self::EVENTS as $row) {
            $all[] = $row['trigger'];
            array_push($all, ...$row['aliases']);
        }

        return array_values(array_unique($all));
    }
}
