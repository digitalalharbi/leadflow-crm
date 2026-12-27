<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\IntakeEvent;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\TrackingLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sources that are not an ad platform and need no platform's keys: a site, an external CRM, a QR or smart link, an API key.
 * One answer each, in the same shape: the unified status word, the last thing that got in, the last thing refused and why, and
 * the numbers of people with the list that opens each of them (`source_channel=<key>` on the leads list, built by `eventScope`
 * below, so a number and the list behind it come from one definition).
 *
 *   received    people taken in as new in the period (distinct leads)
 *   returning   people who registered again through the same source (distinct leads, kept as events on the same lead)
 *   unique      distinct people the source brought or brought back: never more than received + returning, never a raw row count
 *
 * Read under the tenant scope: another workspace's events, links and leads are not seen, whatever the ids.
 */
class NonAdSources
{
    public const KEYS = ['website', 'external_crm', 'qr', 'api_key'];

    /** A refusal this recent, with nothing taken in since, is a source that is failing; an older one is history. */
    private const REFUSED_OUTCOMES = [IntakeEvent::REJECTED, IntakeEvent::FAILED, IntakeEvent::UNMAPPED];

    public static function isKey(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /**
     * Narrow a query on lead_source_events to the events of one of these sources. The same call builds the counts here and the
     * list on the leads screen.
     */
    public static function eventScope(Builder|\Illuminate\Database\Query\Builder $events, string $key): void
    {
        match ($key) {
            'website' => $events->where('lead_source_events.provider', IntegrationProvider::LandingForm->value),
            // An older event has no marker: it came through the signed webhook, which is the only generic path that predates the marker.
            'external_crm' => $events->where('lead_source_events.provider', IntegrationProvider::GenericWebhook->value)
                ->whereRaw("coalesce(lead_source_events.payload->>'_via', 'webhook') = 'webhook'"),
            'api_key' => $events->where('lead_source_events.provider', IntegrationProvider::GenericWebhook->value)
                ->whereRaw("lead_source_events.payload->>'_via' = 'api_key'"),
            // The person's first door was a link marked as a QR code.
            'qr' => $events->whereIn('lead_source_events.lead_id', Lead::query()->reorder()
                ->whereIn('first_touch_link_id', TrackingLink::query()->where('kind', 'qr')->select('id'))->select('id')),
        };
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    public function read(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $since = CarbonImmutable::now()->subDays($days);
        $summary = (new IntegrationCapabilities)->summary();

        return array_map(fn (string $key) => $this->one($key, $days, $since, $summary[$key]['status'] ?? IntegrationCapabilities::IMPLEMENTED), self::KEYS);
    }

    /** @return array<string,mixed> */
    private function one(string $key, int $days, CarbonImmutable $since, string $status): array
    {
        $events = fn () => tap(LeadSourceEvent::query()->reorder(), fn ($q) => self::eventScope($q, $key));

        $row = $events()->where('received_at', '>=', $since)
            ->selectRaw('count(distinct lead_id) filter (where not was_duplicate) as received, count(distinct lead_id) filter (where was_duplicate) as returning, count(distinct lead_id) as uniq')
            ->first();

        $last = $events()->max('received_at');
        $lastAt = $last ? CarbonImmutable::parse($last) : null;

        $refused = $this->lastRefusal($key);
        // A refusal counts as a failure only while nothing has been taken in since it.
        $failing = $refused !== null && ($lastAt === null || CarbonImmutable::parse($refused['at'])->gt($lastAt));
        $silentAfter = SilenceThreshold::hours($this->providerOf($key), [], (int) $events()->where('received_at', '>=', CarbonImmutable::now()->subDays(SilenceThreshold::WINDOW_DAYS))->distinct()->count('lead_id'));

        return [
            'key' => $key,
            'status' => $status,
            'state' => match (true) {
                $failing => 'failing',
                $lastAt === null => 'never',
                $lastAt->lt(CarbonImmutable::now()->subHours($silentAfter)) => 'quiet',
                default => 'ok',
            },
            'period_days' => $days,
            'last_success_at' => $lastAt?->toIso8601String(),
            'last_error' => $refused,
            'received' => (int) ($row->received ?? 0),
            'returning' => (int) ($row->returning ?? 0),
            'unique' => (int) ($row->uniq ?? 0),
        ];
    }

    /**
     * The newest thing the intake ledger refused for this source, with the reason it was refused. Null when nothing was.
     *
     * @return array{reason:string, detail:?string, outcome:string, at:string}|null
     */
    private function lastRefusal(string $key): ?array
    {
        $q = IntakeEvent::query()->reorder()->whereIn('outcome', self::REFUSED_OUTCOMES);

        match ($key) {
            'website' => $q->where('provider', IntegrationProvider::LandingForm->value),
            'external_crm' => $q->where('provider', IntegrationProvider::GenericWebhook->value)->whereRaw("coalesce(payload->>'_via', 'webhook') = 'webhook'"),
            'api_key' => $q->where('provider', IntegrationProvider::GenericWebhook->value)->whereRaw("payload->>'_via' = 'api_key'"),
            'qr' => $q->whereIn('tracking_link_id', TrackingLink::query()->where('kind', 'qr')->select('id')),
        };

        $event = $q->orderByDesc('received_at')->first(['outcome', 'outcome_reason', 'received_at']);

        if ($event === null) {
            return null;
        }

        $text = (string) $event->outcome_reason;

        return [
            'reason' => $this->reasonCode($event->outcome, $text),
            // What the ingestion said, kept for the tooltip: the screen shows the short code's label, never this sentence.
            'detail' => $text !== '' ? mb_substr($text, 0, 200) : null,
            'outcome' => (string) $event->outcome,
            'at' => $event->received_at->toIso8601String(),
        ];
    }

    /** The ingestion's own sentences, as short codes the screen can say in its language. */
    private function reasonCode(string $outcome, string $text): string
    {
        return match (true) {
            $outcome === IntakeEvent::UNMAPPED => 'unmapped_form',
            str_starts_with($text, 'A lead needs at least a phone') => 'no_contact',
            str_starts_with($text, 'The phone number could not be parsed') => 'phone_invalid',
            $text === '' => $outcome,
            default => 'other',
        };
    }

    private function providerOf(string $key): IntegrationProvider
    {
        return $key === 'website' ? IntegrationProvider::LandingForm : IntegrationProvider::GenericWebhook;
    }
}
