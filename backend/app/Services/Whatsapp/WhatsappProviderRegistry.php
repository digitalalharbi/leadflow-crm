<?php

namespace App\Services\Whatsapp;

use App\Models\Integration;

/**
 * The WhatsApp providers Mohtam can talk to, what each one can really do, and which one answers a workspace.
 *
 * One adapter per provider behind `WhatsappProviderInterface`; this registry is the only place that knows the list,
 * so a fourth provider is one adapter and one row here. A capability is `yes`, `no` or `conditional` (true only when
 * the provider has been seen to deliver it for this account), never assumed: a provider is never credited with
 * attribution or approval it has not shown. Nothing here sends anything.
 */
class WhatsappProviderRegistry
{
    public const CLOUD = 'whatsapp_cloud';

    public const WSLA = 'wsla';

    public const MOCK = 'mock';

    /** The states a provider can be in for one workspace. `awaiting_credentials` is never shown as working. */
    public const NOT_CONNECTED = 'not_connected';

    public const AWAITING_CREDENTIALS = 'awaiting_credentials';

    public const SANDBOX = 'sandbox';

    public const CONFIGURED = 'configured';

    /** @var array<string,array{label:string, official:bool, capabilities:array<string,string>}> */
    private const PROVIDERS = [
        self::CLOUD => [
            'label' => 'Meta Cloud API',
            'official' => true,
            'capabilities' => [
                'text' => 'yes', 'template' => 'yes', 'document' => 'yes',
                'window_enforced' => 'yes', 'template_only_outside_window' => 'yes',
                'inbound_webhook' => 'yes', 'signed_webhook' => 'yes', 'delivery_receipts' => 'yes',
                // Click-to-WhatsApp referral arrives only for the campaign types Meta documents; never assumed for a link.
                'referral_attribution' => 'conditional',
                'check_window' => 'no', 'media_kinds' => 'no', 'reconcile_by_reference' => 'no',
            ],
        ],
        self::WSLA => [
            'label' => 'WSLA',
            'official' => false,
            'capabilities' => [
                'text' => 'yes', 'template' => 'yes', 'document' => 'yes',
                'window_enforced' => 'yes', 'template_only_outside_window' => 'yes',
                // Capture only: its payload shape is undocumented, so no reply is mapped to a lead from it yet.
                'inbound_webhook' => 'conditional', 'signed_webhook' => 'no', 'delivery_receipts' => 'conditional',
                'referral_attribution' => 'no',
                // Endpoints WSLA lists, whose reply fields are undocumented: read defensively, "not proven" never opens a gate.
                'check_window' => 'conditional', 'validate_template' => 'conditional', 'media_kinds' => 'conditional',
                'media_limits' => 'conditional', 'template_header_button_components' => 'no',
                // WSLA's message-status takes the provider's message id; there is no lookup by our own reference.
                'reconcile_by_reference' => 'no',
            ],
        ],
        self::MOCK => [
            'label' => 'Sandbox',
            'official' => false,
            'capabilities' => [
                'text' => 'yes', 'template' => 'yes', 'document' => 'yes',
                'window_enforced' => 'no', 'template_only_outside_window' => 'no',
                'inbound_webhook' => 'no', 'signed_webhook' => 'no', 'delivery_receipts' => 'no',
                'referral_attribution' => 'no',
            ],
        ],
    ];

    public function __construct(
        private WhatsappCloudProvider $cloud,
        private WslaWhatsappProvider $wsla,
        private MockWhatsappProvider $mock,
    ) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::PROVIDERS);
    }

    public function adapter(string $key): WhatsappProviderInterface
    {
        return match ($key) {
            self::CLOUD => $this->cloud,
            self::WSLA => $this->wsla,
            default => $this->mock,
        };
    }

    /** @return array<string,string> capability => yes|no|conditional */
    public function capabilities(string $key): array
    {
        return (self::PROVIDERS[$key] ?? self::PROVIDERS[self::MOCK])['capabilities'];
    }

    public function can(string $key, string $capability): bool
    {
        return ($this->capabilities($key)[$capability] ?? 'no') === 'yes';
    }

    /** Which provider answers this integration: the one whose credentials it holds, else the sandbox. */
    public function keyFor(?Integration $integration, bool $live): string
    {
        if (! $live) {
            return self::MOCK;
        }

        return ($integration?->config['provider'] ?? null) === 'wsla' ? self::WSLA : self::CLOUD;
    }

    /**
     * Where one workspace stands with WhatsApp, in words a screen can show.
     *
     * Outside local and testing an unconfigured workspace is `awaiting_credentials`, not a sandbox that reports
     * success: a message nobody received must never look sent.
     *
     * @return array{provider:string, label:string, official:bool, state:string, can_send:bool, capabilities:array<string,string>}
     */
    public function describe(?Integration $integration, bool $live, bool $canSend): array
    {
        $key = $this->keyFor($integration, $live);
        $meta = self::PROVIDERS[$key];

        $state = match (true) {
            $integration === null => self::NOT_CONNECTED,
            $live => self::CONFIGURED,
            $canSend => self::SANDBOX,
            default => self::AWAITING_CREDENTIALS,
        };

        return [
            'provider' => $key,
            'label' => $meta['label'],
            'official' => $meta['official'],
            'state' => $state,
            'can_send' => $canSend,
            'capabilities' => $meta['capabilities'],
        ];
    }

    /** The provider list, for the screen that lets an admin choose. @return list<array{provider:string,label:string,official:bool,capabilities:array<string,string>}> */
    public function catalogue(): array
    {
        return array_map(fn (string $key) => ['provider' => $key] + array_intersect_key(self::PROVIDERS[$key], array_flip(['label', 'official', 'capabilities'])), array_values(array_diff($this->keys(), [self::MOCK])));
    }
}
