<?php

namespace App\Domain\Intake;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\ClickIds;
use App\Domain\Tracking\PlatformCapabilities;
use App\Enums\IntegrationProvider;
use App\Models\IntakeEvent;
use App\Models\Lead;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes what arrived, once.
 *
 * The same provider event arriving again (a retried webhook, a pull that overlaps the last one) is the same row seen
 * once more: `seen_count` goes up, nothing else is created, so "received" and "unique" are two honest numbers.
 * The key is channel + event type + the provider's id inside the tenant; an event with no id has no key and is its own row.
 *
 * Never allowed to cost the lead: callers go through `safely()`.
 */
class IntakeLedger
{
    /** Provider => the kind of thing it delivers. */
    private const TYPE_OF = [
        'landing_form' => 'landing_submit',
        'google_sheets' => 'sheet_row',
        'csv_import' => 'import_row',
        'generic_webhook' => 'webhook',
        'whatsapp' => 'whatsapp_message',
        'manual' => 'manual',
    ];

    /** Evidence, strongest first. */
    public const LEVELS = ['provider', 'link', 'click', 'utm', 'none'];

    public static function retentionDays(): int
    {
        return max(1, (int) config('retention.intake_payload_days', 90));
    }

    /**
     * @return array{event:IntakeEvent, created:bool}
     */
    public function record(IncomingLead $in, string $outcome, ?Lead $lead = null, ?string $reason = null, ?CarbonInterface $occurredAt = null, ?int $sourceEventId = null, ?int $projectId = null): array
    {
        $now = now();
        $channel = $this->channelOf($in);
        $type = self::TYPE_OF[$in->provider->value] ?? 'lead_form';
        $key = filled($in->providerLeadId) ? mb_substr("{$channel}|{$type}|{$in->providerLeadId}", 0, 255) : null;

        if ($key !== null && ($seen = $this->seenAgain($key, $now))) {
            return ['event' => $seen, 'created' => false];
        }

        [$level, $evidence] = $this->evidenceOf($in, $channel);
        $clickIds = ClickIds::from($in->rawPayload);

        $attributes = [
            'project_id' => $lead?->project_id ?? $projectId ?? $in->projectId,
            'lead_id' => $lead?->id,
            'lead_source_event_id' => $sourceEventId,
            'channel' => $channel,
            'provider' => $in->provider->value,
            'event_type' => $type,
            'external_event_id' => $this->cut($in->providerLeadId),
            'external_campaign_id' => $this->cut($in->campaignId),
            'external_adset_id' => $this->cut($in->adsetId),
            'external_ad_id' => $this->cut($in->adId),
            'external_form_id' => $this->cut($in->formId),
            'dedupe_key' => $key,
            'seen_count' => 1,
            'first_seen_at' => $now, 'last_seen_at' => $now,
            'occurred_at' => $occurredAt ?? $now, 'received_at' => $now,
            'utm_source' => $this->cut($in->utmSource), 'utm_medium' => $this->cut($in->utmMedium), 'utm_campaign' => $this->cut($in->utmCampaign),
            'utm_term' => $this->cut($in->utmTerm), 'utm_content' => $this->cut($in->utmContent),
            'click_id' => $this->cut($in->clickId, 512),
            'click_ids' => $clickIds ?: null,
            'referrer' => $in->referrer !== null ? mb_substr($in->referrer, 0, 1000) : null,
            'evidence_level' => $level, 'evidence' => $evidence,
            'outcome' => $outcome, 'outcome_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'payload' => $in->rawPayload !== [] ? PayloadRedactor::redact($in->rawPayload) : null,
            'retention_until' => $now->copy()->addDays(self::retentionDays()),
        ];

        try {
            // A savepoint: on Postgres a unique violation aborts the surrounding transaction, and a lost race must not take the lead with it.
            $event = DB::transaction(fn () => IntakeEvent::create($attributes));

            return ['event' => $event, 'created' => true];
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505' && $key !== null && ($seen = $this->seenAgain($key, $now))) {
                return ['event' => $seen, 'created' => false];
            }

            throw $e;
        }
    }

    /** An event that was kept as unfilable moves on once someone maps it: the row learns its project and lead, and says so. */
    public function resolve(IntakeEvent $event, ?int $projectId, ?Lead $lead, string $outcome = IntakeEvent::ACCEPTED, ?string $reason = null): IntakeEvent
    {
        $event->forceFill([
            'project_id' => $projectId ?? $event->project_id,
            'lead_id' => $lead?->id ?? $event->lead_id,
            'outcome' => $outcome,
            'outcome_reason' => $reason,
        ])->save();

        return $event;
    }

    /** Runs the write; a failure is logged with no personal data and costs nothing. */
    public function safely(callable $write): ?array
    {
        try {
            return DB::transaction($write);
        } catch (\Throwable $e) {
            Log::warning('intake_ledger_failed', ['error' => class_basename($e)]);

            return null;
        }
    }

    /**
     * What the source tells us about where this came from, and how far to trust it.
     *
     * provider  a platform's own delivery (its lead id, or the campaign/ad/form ids it put on the lead)
     * link      it came through one of our tracking links
     * click     a platform click id travelled with it
     * utm       only UTM tags, which anyone can write
     * none      nothing
     *
     * @return array{0:string,1:list<string>}
     */
    private function evidenceOf(IncomingLead $in, string $channel): array
    {
        $kinds = [];
        $native = PlatformCapabilities::isPaid($channel) && in_array($in->provider, [IntegrationProvider::Meta, IntegrationProvider::TikTok, IntegrationProvider::Snapchat, IntegrationProvider::GoogleAds, IntegrationProvider::LinkedIn, IntegrationProvider::X], true);

        if ($native && (filled($in->campaignId) || filled($in->adId) || filled($in->adsetId) || filled($in->formId) || filled($in->providerLeadId))) {
            $kinds[] = 'provider_ids';
        }

        if (filled($in->trackingToken)) {
            $kinds[] = 'link';
        }

        if (filled($in->clickId) || ClickIds::from($in->rawPayload) !== []) {
            $kinds[] = 'click_id';
        }

        if (filled($in->utmSource) || filled($in->utmCampaign) || filled($in->utmMedium)) {
            $kinds[] = 'utm';
        }

        $level = match (true) {
            in_array('provider_ids', $kinds, true) => 'provider',
            in_array('link', $kinds, true) => 'link',
            in_array('click_id', $kinds, true) => 'click',
            in_array('utm', $kinds, true) => 'utm',
            default => 'none',
        };

        return [$level, $kinds];
    }

    private function channelOf(IncomingLead $in): string
    {
        return PlatformCapabilities::sourceOf($in->platform) ?? PlatformCapabilities::sourceOf($in->provider->value) ?? $in->provider->value;
    }

    private function seenAgain(string $key, CarbonInterface $now): ?IntakeEvent
    {
        $event = IntakeEvent::query()->where('dedupe_key', $key)->first();

        if ($event !== null) {
            IntakeEvent::query()->whereKey($event->id)->update(['seen_count' => DB::raw('seen_count + 1'), 'last_seen_at' => $now]);
            $event->refresh();
        }

        return $event;
    }

    private function cut(?string $value, int $max = 191): ?string
    {
        return filled($value) ? mb_substr(trim($value), 0, $max) : null;
    }
}
