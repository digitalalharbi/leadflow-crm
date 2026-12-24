<?php

namespace App\Models;

use App\Domain\Conversions\ConversionEvent;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One sales outcome on its way back to the ad platform that produced the lead.
 */
class ConversionExport extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    /** Not a failure: the workspace simply has not connected that platform yet. */
    public const AWAITING_CREDENTIALS = 'awaiting_credentials';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** Nothing to send: the lead carries no identifier the platform could match. */
    public const UNMATCHABLE = 'unmatchable';

    /** Held back: the person refused tracking (checked again at the moment of sending). */
    public const BLOCKED_CONSENT = 'blocked_consent';

    /** The platform is not switched on for outcome feedback yet: AWAITING_PROVIDER_APPROVAL. */
    public const AWAITING_APPROVAL = 'awaiting_provider_approval';

    /** The platform's event or account type is not confirmed, or the workspace has not mapped the event. */
    public const UNSUPPORTED = 'unsupported';

    /** A worker holds it right now. Claimed atomically so two workers never send the same outcome. */
    public const SENDING = 'sending';

    protected $fillable = [
        'lead_id', 'project_id', 'platform', 'event', 'event_id', 'value', 'currency', 'value_basis',
        'occurred_at', 'status', 'attempts', 'last_error', 'sent_at', 'request_summary',
        'consent_state', 'blocked_reason', 'last_attempt_at',
    ];

    /**
     * The id the platform sees, and dedupes on. Derived from what the outcome *is* (workspace, person, platform,
     * event), never from a row number, so re-recording or re-sending the same outcome is one conversion.
     */
    public static function eventIdFor(int $tenantId, int $leadId, string $platform, string $event): string
    {
        return 'mhtm_'.md5("{$tenantId}:{$leadId}:{$platform}:{$event}");
    }

    /** What exporters send as the platform-side dedupe key; older rows without one keep the id they were sent under. */
    public function externalEventId(): string
    {
        return $this->event_id ?: 'leadflow-'.$this->id;
    }

    public function attempts()
    {
        return $this->hasMany(ConversionExportAttempt::class);
    }

    protected function casts(): array
    {
        return [
            'event' => ConversionEvent::class,
            'value' => 'decimal:2',
            'occurred_at' => 'datetime',
            'sent_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'request_summary' => 'array',
        ];
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    /** Ready to try: queued, or waiting on credentials that may now exist. */
    public function scopeSendable($query)
    {
        return $query->whereIn('status', [self::PENDING, self::AWAITING_CREDENTIALS]);
    }
}
