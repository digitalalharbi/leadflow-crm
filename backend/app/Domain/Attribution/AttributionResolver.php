<?php

namespace App\Domain\Attribution;

use App\Domain\Tracking\EventType;
use App\Domain\Tracking\PlatformCapabilities;
use App\Models\IntakeEvent;
use App\Models\Lead;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Works out where a lead came from, from evidence only. Computes; writes nothing (see AttributionLedger).
 *
 * THE RULES (stated, because a number nobody can explain is an invented number)
 *
 *  - A TOUCH is one documented arrival: a platform's own delivery (intake event with the platform's ids), a click on one of
 *    our tracking links, a platform click id, or a UTM tag. Each carries its evidence level: provider > link > click > utm.
 *  - The FIRST DOCUMENTED TOUCH is the earliest touch that has any evidence, in or out of the window.
 *  - The CREDITED TOUCH is the last ELIGIBLE touch: evidence-bearing, no later than the lead's acceptance (plus a few
 *    minutes for the event that made the lead), and no earlier than `window_days` before it.
 *  - VERIFIED only when the credited touch is the platform's own delivery. A link, a click id or a UTM is INFERRED:
 *    somebody wrote it, so it never reads as the platform's word. Nothing ever upgrades a guess.
 *  - UNATTRIBUTED says why: manual_entry, imported_history, paid_platform_missing_ids, no_touch, outside_window.
 *  - Being in the same project as an ad is not a touch.
 */
final class AttributionResolver
{
    public const DEFAULT_WINDOW_DAYS = 30;

    /** The event that made the lead is stamped a moment after the lead; this much later still counts as the same arrival. */
    private const ARRIVAL_SLACK_MINUTES = 10;

    private const RANK = ['provider' => 4, 'link' => 3, 'click' => 2, 'utm' => 1, 'none' => 0];

    private const BASIS = ['provider' => 'provider_ids', 'link' => 'link', 'click' => 'click_id', 'utm' => 'utm_claim'];

    public static function windowDays(): int
    {
        return max(1, min(365, (int) config('attribution.window_days', self::DEFAULT_WINDOW_DAYS)));
    }

    /**
     * @return array{status:string,basis:?string,reason:?string,window_days:int,touch_count:int,first_touch:?array<string,mixed>,credited_touch:?array<string,mixed>,channel:?string,campaign_key:?string,touches:list<array<string,mixed>>}
     */
    public function resolve(Lead $lead, ?int $windowDays = null): array
    {
        $window = $windowDays ?? self::windowDays();
        $accepted = $lead->created_at ?? Carbon::now();
        $touches = $this->touches($lead);
        $evidenced = $touches->filter(fn (array $t) => $t['level'] !== 'none')->values();

        $first = $evidenced->first();
        $from = $accepted->copy()->subDays($window);
        $until = $accepted->copy()->addMinutes(self::ARRIVAL_SLACK_MINUTES);

        $eligible = $evidenced->filter(fn (array $t) => $t['at']->between($from, $until))->values();
        // Last by time; on a tie the stronger evidence is the one credited.
        $credited = $eligible->sortBy([['at', 'asc'], ['rank', 'asc']])->last();

        $base = [
            'window_days' => $window,
            'touch_count' => $touches->count(),
            'first_touch' => $first ? $this->present($first, $from, $until) : null,
            'touches' => $touches->map(fn (array $t) => $this->present($t, $from, $until))->all(),
        ];

        if ($credited === null) {
            return $base + [
                'status' => 'unattributed', 'basis' => null, 'reason' => $this->whyNot($lead, $touches, $evidenced),
                'credited_touch' => null, 'channel' => $first['channel'] ?? null, 'campaign_key' => null,
            ];
        }

        $verified = $credited['level'] === 'provider';

        return $base + [
            'status' => $verified ? 'verified' : 'inferred',
            'basis' => self::BASIS[$credited['level']],
            // An inferred answer says what keeps it from being verified.
            'reason' => $verified ? null : 'not_platform_delivery',
            'credited_touch' => $this->present($credited, $from, $until),
            'channel' => $credited['channel'],
            'campaign_key' => $credited['campaign_key'],
        ];
    }

    /** @return Collection<int,array<string,mixed>> oldest first */
    public function touches(Lead $lead): Collection
    {
        $touches = collect();

        $intake = IntakeEvent::query()->where('lead_id', $lead->id)->orderBy('occurred_at')->orderBy('id')->get();

        foreach ($intake as $e) {
            $touches->push([
                'kind' => 'intake', 'level' => $e->evidence_level, 'rank' => self::RANK[$e->evidence_level] ?? 0,
                'at' => $e->occurred_at, 'channel' => $e->channel,
                'campaign_key' => $e->external_campaign_id ?: $e->utm_campaign,
                'campaign_id' => $e->external_campaign_id, 'ad_id' => $e->external_ad_id, 'form_id' => $e->external_form_id,
                'intake_event_id' => $e->id, 'tracking_link_id' => $e->tracking_link_id,
            ]);
        }

        // Clicks on our own links, before and after the form: each is a touch with link evidence.
        $events = TrackingEvent::query()->where('lead_id', $lead->id)
            ->whereIn('event_type', EventType::touchValues())->whereNotNull('tracking_link_id')
            ->orderBy('occurred_at')->orderBy('id')->get(['tracking_link_id', 'occurred_at']);

        if ($events->isNotEmpty()) {
            $links = TrackingLink::withTrashed()->whereIn('id', $events->pluck('tracking_link_id')->unique())->get()->keyBy('id');

            foreach ($events as $e) {
                $link = $links->get($e->tracking_link_id);

                if ($link === null) {
                    continue;
                }

                $touches->push([
                    'kind' => 'link', 'level' => 'link', 'rank' => self::RANK['link'], 'at' => $e->occurred_at,
                    'channel' => PlatformCapabilities::sourceOf($link->channel) ?? $link->channel,
                    'campaign_key' => $link->campaign_id ? 'link:'.$link->campaign_id : ($link->utm_campaign ?: null),
                    'campaign_id' => null, 'ad_id' => null, 'form_id' => null, 'intake_event_id' => null, 'tracking_link_id' => $link->id,
                ]);
            }
        }

        // A lead from before the ledger has no intake row: its own columns are the evidence it was stored with, and no more.
        if ($intake->isEmpty()) {
            $legacy = $this->fromColumns($lead);

            if ($legacy !== null) {
                $touches->push($legacy);
            }
        }

        return $touches->sortBy([['at', 'asc'], ['rank', 'desc']])->values();
    }

    /** @return array<string,mixed>|null */
    private function fromColumns(Lead $lead): ?array
    {
        $platform = $lead->platform instanceof \BackedEnum ? $lead->platform->value : (string) $lead->platform;
        $channel = PlatformCapabilities::sourceOf($platform) ?? PlatformCapabilities::sourceOf((string) $lead->provider) ?? (($platform !== '') ? $platform : null);
        $nativeProvider = in_array((string) $lead->provider, ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x'], true);
        $hasIds = filled($lead->campaign_id) || filled($lead->ad_id) || filled($lead->adset_id) || filled($lead->form_id) || filled($lead->provider_lead_id);

        $level = match (true) {
            $nativeProvider && PlatformCapabilities::isPaid($channel) && $hasIds => 'provider',
            filled($lead->first_touch_link_id) || filled($lead->last_touch_link_id) => 'link',
            filled($lead->click_id) => 'click',
            filled($lead->utm_source) || filled($lead->utm_campaign) => 'utm',
            default => 'none',
        };

        if ($level === 'none') {
            return null;
        }

        return [
            'kind' => 'legacy', 'level' => $level, 'rank' => self::RANK[$level], 'at' => $lead->created_at ?? Carbon::now(), 'channel' => $channel,
            'campaign_key' => $lead->campaign_id ?: $lead->utm_campaign, 'campaign_id' => $lead->campaign_id, 'ad_id' => $lead->ad_id, 'form_id' => $lead->form_id,
            'intake_event_id' => null, 'tracking_link_id' => $lead->first_touch_link_id ?? $lead->last_touch_link_id,
        ];
    }

    /** @param Collection<int,array<string,mixed>> $touches @param Collection<int,array<string,mixed>> $evidenced */
    private function whyNot(Lead $lead, Collection $touches, Collection $evidenced): string
    {
        return match (true) {
            (string) $lead->provider === 'manual' => 'manual_entry',
            $lead->history_imported_at !== null => 'imported_history',
            $evidenced->isNotEmpty() => 'outside_window',
            $this->isPaid($lead) => 'paid_platform_missing_ids',
            default => 'no_touch',
        };
    }

    private function isPaid(Lead $lead): bool
    {
        $platform = $lead->platform instanceof \BackedEnum ? $lead->platform->value : (string) $lead->platform;

        return PlatformCapabilities::isPaid(PlatformCapabilities::sourceOf($platform));
    }

    /** @param array<string,mixed> $t @return array<string,mixed> ids and times only: no contact detail is ever copied here */
    private function present(array $t, Carbon $from, Carbon $until): array
    {
        return [
            'kind' => $t['kind'], 'level' => $t['level'], 'channel' => $t['channel'], 'at' => $t['at']->toIso8601String(),
            'in_window' => $t['at']->between($from, $until),
            'campaign_id' => $t['campaign_id'], 'ad_id' => $t['ad_id'], 'form_id' => $t['form_id'],
            'intake_event_id' => $t['intake_event_id'], 'tracking_link_id' => $t['tracking_link_id'],
        ];
    }
}
