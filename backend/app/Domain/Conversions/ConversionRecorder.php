<?php

namespace App\Domain\Conversions;

use App\Domain\Campaigns\AdPlatform;
use App\Models\ConversionExport;
use App\Models\Lead;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Turns a sales outcome into a row waiting to be uploaded.
 *
 * Recording and sending are separate on purpose. A workspace that connects Meta
 * next month should be able to upload last month's conversions, and a platform
 * that is down for an hour must not cost anybody a sale record. So the outcome
 * is written the moment it happens, whatever the state of the integration.
 */
class ConversionRecorder
{
    public function __construct(private readonly ExporterRegistry $registry) {}

    /**
     * @return ConversionExport|null null when there is nowhere to send it
     */
    public function record(Lead $lead, ConversionEvent $event): ?ConversionExport
    {
        // A lead with no platform came from a spreadsheet or a phone call;
        // there is no ad account waiting to hear about it.
        // Facebook and Instagram leads belong to a Meta ad account: keyed by
        // the lead's own word they never matched an exporter and the sale was
        // never reported back to the campaign that produced it.
        $platform = AdPlatform::fromLeadPlatform($lead->platform)?->value;

        if (! $this->registry->has($platform)) {
            return null;
        }

        // Somebody who refused tracking is not reported, and nothing about them is queued or written.
        if (OutcomeGate::consentState($lead) === 'denied') {
            return null;
        }

        $existing = ConversionExport::query()->where('lead_id', $lead->id)->where('platform', $platform)->where('event', $event->value)->first();

        if ($existing) {
            return $existing;
        }

        $value = $event === ConversionEvent::Won ? $this->dealValue($lead) : null;

        $export = new ConversionExport([
            'lead_id' => $lead->id,
            'project_id' => $lead->project_id,
            'platform' => $platform,
            'event' => $event->value,
            'event_id' => ConversionExport::eventIdFor((int) $lead->tenant_id, (int) $lead->id, $platform, $event->value),
            'occurred_at' => now(),
            'value' => $value,
            'value_basis' => $value === null ? null : ($lead->deal_value_minor !== null && $lead->deal_value_minor > 0 ? 'confirmed' : 'estimated'),
            'currency' => $lead->tenant?->settings?->currency ?? 'SAR',
            'consent_state' => OutcomeGate::consentState($lead),
        ]);

        // Platform approval, credentials and support decide whether it waits or goes.
        $verdict = OutcomeGate::evaluate($export, $lead);
        $export->status = $verdict['status'];
        $export->blocked_reason = $verdict['reason'];

        try {
            $export->save();
        } catch (UniqueConstraintViolationException) {
            // A parallel worker recorded the same outcome first: that row is the outcome.
            return ConversionExport::query()->where('lead_id', $lead->id)->where('platform', $platform)->where('event', $event->value)->first();
        }

        return $export;
    }

    /**
     * What the deal was worth.
     *
     * The midpoint of the stated budget, which is an estimate and is treated as
     * one: the optimiser needs relative value — this buyer was worth more than
     * that one — far more than it needs an exact figure nobody recorded.
     */
    private function dealValue(Lead $lead): ?float
    {
        // What it actually closed for, when somebody recorded it. Only without
        // that does the buyer's stated budget stand in as an estimate.
        if ($lead->deal_value_minor !== null && $lead->deal_value_minor > 0) {
            return round($lead->deal_value_minor / 100, 2);
        }

        $min = $lead->budget_min;
        $max = $lead->budget_max;

        return match (true) {
            $min !== null && $max !== null => round(((float) $min + (float) $max) / 2, 2),
            $min !== null => (float) $min,
            $max !== null => (float) $max,
            default => null,
        };
    }
}
