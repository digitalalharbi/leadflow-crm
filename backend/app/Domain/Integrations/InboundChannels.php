<?php

namespace App\Domain\Integrations;

use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Models\LeadMessage;
use App\Models\TenantSetting;
use Carbon\CarbonImmutable;

/**
 * WhatsApp and email as sources of what customers write: one row each, in the shape the sync board's sources have, so
 * the same rules (`isSilent`) and the same lists read them. A channel that never received anything is not a source
 * the workspace uses, so it is `never` and inactive, never silent. Reading goes through `LeadMessage`'s tenant scope.
 */
class InboundChannels
{
    private const CHANNELS = ['whatsapp' => MessageChannel::Whatsapp, 'email' => MessageChannel::Email];

    /** @return list<array<string,mixed>> */
    public function rows(CarbonImmutable $now): array
    {
        $settings = TenantSetting::query()->first();
        $rows = [];

        foreach (self::CHANNELS as $key => $channel) {
            $base = fn () => LeadMessage::query()->where('direction', MessageDirection::Inbound->value)->where('channel', $channel->value);
            $last = $base()->max('created_at');
            $arrivals = $last === null ? 0 : $base()->where('created_at', '>=', $now->subDays(SilenceThreshold::WINDOW_DAYS))->count();
            $owner = $settings?->{$key.'_silent_after_hours'};
            $after = SilenceThreshold::forChannel($key, $owner === null ? null : (int) $owner, $arrivals);
            $lastAt = $last === null ? null : CarbonImmutable::parse($last);

            $status = match (true) {
                $lastAt === null => 'never',
                $lastAt->lt($now->subHours($after)) => 'silent',
                default => 'ok',
            };

            $rows[] = [
                'id' => $key.'_inbound',
                'provider' => $key,
                'name' => $key === 'whatsapp' ? 'WhatsApp' : 'Email',
                'mode' => 'inbound',
                'active' => $lastAt !== null,
                'state' => 'ok',
                'last_synced_at' => null,
                'last_event_at' => $lastAt?->toIso8601String(),
                'delivery' => ['status' => $status, 'reason' => $status === 'silent' ? 'no_leads_quiet' : null, 'silent_after_hours' => $after, 'last_event_at' => $lastAt?->toIso8601String()],
                'last_error' => null,
                'consecutive_failures' => 0,
                'unresolved_rows' => 0,
            ];
        }

        return $rows;
    }
}
