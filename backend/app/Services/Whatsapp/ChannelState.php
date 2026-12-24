<?php

namespace App\Services\Whatsapp;

use App\Enums\MessageChannel;
use App\Models\Integration;
use App\Models\MessageTemplate;

/**
 * Where a workspace's WhatsApp channel really stands, in six words and never above what has been shown.
 *
 * not_configured   no connection, or no token (the sandbox never counts: it is not a channel)
 * awaiting_approval a token is saved but the connection has not been tested yet
 * connection_tested the provider answered the test, but no template is approved for sending yet
 * ready_to_send    connection tested and at least one approved template (on WSLA: validated by the provider too)
 * receive_tested   ready, and a real inbound message has been seen (set by the receive path, never by this class)
 * failed           the provider refused the token or the last call failed
 *
 * A key being present proves none of this; each step is a recorded fact on the integration.
 */
final class ChannelState
{
    public const NOT_CONFIGURED = 'not_configured';

    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const CONNECTION_TESTED = 'connection_tested';

    public const READY_TO_SEND = 'ready_to_send';

    public const RECEIVE_TESTED = 'receive_tested';

    public const FAILED = 'failed';

    public static function of(?Integration $integration, bool $live): string
    {
        if ($integration === null || ! $live || $integration->is_active === false) {
            return self::NOT_CONFIGURED;
        }

        if ($integration->status === Integration::ERROR) {
            return self::FAILED;
        }

        $config = $integration->config ?? [];

        if (blank($config['connection_tested_at'] ?? null)) {
            return self::AWAITING_APPROVAL;
        }

        $wsla = ($config['provider'] ?? null) === 'wsla';

        $approved = MessageTemplate::query()
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('is_active', true)
            ->where('approval_status', 'approved')
            ->whereNotNull('meta_template_name')
            ->when($wsla, fn ($q) => $q->where('provider_validation', 'validated'))
            ->exists();

        if (! $approved) {
            return self::CONNECTION_TESTED;
        }

        return filled($config['receive_tested_at'] ?? null) ? self::RECEIVE_TESTED : self::READY_TO_SEND;
    }
}
