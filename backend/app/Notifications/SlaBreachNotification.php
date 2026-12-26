<?php

namespace App\Notifications;

use App\Domain\Notifications\NotificationTemplates;
use App\Models\Lead;
use App\Notifications\Concerns\MailsByPreference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * The rung of the SLA ladder that reaches a person.
 *
 * The sweeper wrote "تذكير آلي" and "تصعيد آلي للإدارة" into the lead's
 * timeline and sent nothing. A reminder nobody receives is not a reminder, and
 * an escalation to management that management is never told about is the
 * failure the whole ladder exists to prevent — the lead goes cold while the
 * product records, accurately, that it noticed.
 */
class SlaBreachNotification extends Notification implements ShouldQueue
{
    use MailsByPreference, Queueable;

    public const REMIND = 'remind';

    public const ESCALATE = 'escalate';

    /** The contact sequence tried the lead as many times as it was allowed to and nobody answered. */
    public const EXHAUSTED = 'exhausted';

    /** Nobody owns the lead and the first-contact target has passed: told to the managers. */
    public const UNASSIGNED = 'unassigned';

    /** The lead's own first-contact deadline (its project, source and priority counted) passed with nobody having reached out. */
    public const DEADLINE = 'deadline';

    public function __construct(
        public Lead $lead,
        /** `remind` to the owner, `escalate` to the people above them. */
        public string $stage,
        public int $ageMinutes,
        public int $attempts = 0,
    ) {}

    public function alertCategory(): ?string
    {
        return 'sla_breach';
    }

    public function alertContent(): array
    {
        $data = $this->toDatabase(null);

        return ['title' => $data['title'], 'body' => $data['body'], 'lead_id' => $this->lead->uuid, 'severity' => 'critical'];
    }

    public function toDatabase(?object $notifiable): array
    {
        $title = match ($this->stage) {
            self::EXHAUSTED => 'تعذّر الوصول لعميل',
            self::ESCALATE => 'تصعيد: عميل بلا تواصل',
            self::UNASSIGNED => 'عميل بلا مسؤول تجاوز المهلة',
            self::DEADLINE => 'تجاوز مهلة أول تواصل',
            default => 'تذكير: عميل ينتظر أول تواصل',
        };

        /*
         * The name and the number, because the point of this is that somebody
         * picks up the phone — not that they open the product, find the lead,
         * and then pick up the phone.
         */
        $body = match ($this->stage) {
            self::EXHAUSTED => "{$this->lead->full_name}: {$this->attempts} محاولات اتصال بلا رد.",
            self::ESCALATE => "{$this->lead->full_name} مضى عليه {$this->ageMinutes} دقيقة دون تواصل من المندوب.",
            self::DEADLINE => "{$this->lead->full_name} فاتت مهلة أول تواصل بـ{$this->ageMinutes} دقيقة".($this->lead->assignee ? " — المسؤول: {$this->lead->assignee->name}." : '.'),
            self::UNASSIGNED => "{$this->lead->full_name} ما انسند لأحد منذ {$this->ageMinutes} دقيقة — وزّعه أو خذه بنفسك.",
            default => "{$this->lead->full_name} ينتظر أول تواصل منذ {$this->ageMinutes} دقيقة.",
        };

        $copy = NotificationTemplates::render('sla_'.$this->stage, $notifiable?->locale, [
            'lead_name' => $this->lead->full_name, 'attempts' => $this->attempts, 'minutes' => $this->ageMinutes,
            'owner' => $this->lead->assignee ? ($notifiable?->locale === 'en' ? " — owner: {$this->lead->assignee->name}." : " — المسؤول: {$this->lead->assignee->name}.") : '.',
        ]);

        return [
            'type' => 'sla',
            'stage' => $this->stage,
            'lead_id' => $this->lead->uuid,
            'lead_name' => $this->lead->full_name,
            // Whatever number it has: the normalised one is still dialable, and
            // a reminder to call somebody that shows no number has lost its point.
            'lead_phone' => $this->lead->phone ?? $this->lead->phone_normalized,
            'temperature' => $this->lead->temperature?->value,
            'age_minutes' => $this->ageMinutes,
            'title' => $copy['title'] ?? $title,
            'body' => $copy['body'] ?? $body,
        ];
    }

    public function databaseType(): string
    {
        return 'sla';
    }
}
