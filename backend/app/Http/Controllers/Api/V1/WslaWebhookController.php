<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\IntegrationProvider;
use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\WhatsappEvent;
use App\Services\Whatsapp\WhatsappManager;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Where WSLA posts what a customer wrote.
 *
 * WSLA signs nothing and adds no headers, so the address is the credential:
 * `/wsla/webhook/{integration uuid}/{secret}`, the secret long and random and
 * compared in constant time. A wrong secret and an unknown workspace answer the
 * same 404, so the address cannot be probed to learn which workspaces exist.
 *
 * What WSLA sends is not documented — field names, whether every message
 * arrives or only status changes, whether our own messages come back. So this
 * endpoint does one honest thing: it keeps what arrived, exactly as it arrived,
 * under the workspace that owns the address, for the live test to read. It does
 * not guess a mapping from a payload to a lead; a wrong guess would write a
 * stranger's words into a customer's record. The mapping is added the day the
 * test has shown the real shape, and it will reuse this authentication.
 */
class WslaWebhookController extends Controller
{
    /** Newest deliveries kept per workspace; older ones are discarded. */
    private const KEEP = 50;

    /** Header names whose values never reach the stored record. */
    private const NEVER_STORED = ['authorization', 'cookie', 'x-forwarded-for', 'x-real-ip'];

    public function __construct(
        private WhatsappManager $manager,
        private TenantContext $context,
    ) {}

    public function receive(Request $request, string $uuid, string $secret)
    {
        $integration = $this->context->withoutScope(fn () => Integration::query()
            ->where('uuid', $uuid)
            ->where('provider', IntegrationProvider::Whatsapp)
            ->where('is_active', true)
            ->first());

        $expected = (string) ($integration?->credentials['wsla_webhook_secret'] ?? '');

        if (! $integration
            || ! $this->manager->usesWsla($integration)
            || $expected === ''
            || ! hash_equals($expected, $secret)
        ) {
            // One tally for every refusal: it records that someone is probing,
            // and cannot be made to grow by probing.
            WhatsappEvent::recordRejection(null, null, null, 'wsla_bad_secret');

            return ApiResponse::error('Not found.', null, 404);
        }

        $raw = $request->getContent();

        if (strlen($raw) > (int) config('integrations.webhooks.max_body_bytes')) {
            return ApiResponse::error('Payload too large.', null, 413);
        }

        $decoded = json_decode($raw, true);

        $payload = is_array($decoded)
            ? $decoded
            : ['raw' => Str::limit($raw, 4000, '')];

        $headers = collect($request->headers->all())
            ->except(self::NEVER_STORED)
            ->map(fn ($v) => Str::limit((string) ($v[0] ?? ''), 200, ''))
            ->all();

        $tenant = Tenant::query()->find($integration->tenant_id);

        $this->context->withTenant($tenant, function () use ($integration, $payload, $headers, $request) {
            WhatsappEvent::create([
                'integration_id' => $integration->id,
                'event_id' => (string) Str::uuid(),
                'event_type' => WhatsappEvent::TYPE_WSLA_CAPTURE,
                'outcome' => 'captured',
                'detail' => json_encode([
                    'method' => $request->method(),
                    'content_type' => $request->header('Content-Type'),
                    'headers' => $headers,
                ], JSON_UNESCAPED_UNICODE),
                'payload' => $payload,
            ]);

            $cutoff = WhatsappEvent::query()
                ->where('integration_id', $integration->id)
                ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)
                ->orderByDesc('id')
                ->skip(self::KEEP)
                ->value('id');

            if ($cutoff) {
                WhatsappEvent::query()
                    ->where('integration_id', $integration->id)
                    ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)
                    ->where('id', '<=', $cutoff)
                    ->delete();
            }
        });

        // Answered at once and nothing processed inline: WSLA's own retry
        // behaviour is undocumented, and a slow answer is the likelier way to
        // trigger one.
        return ApiResponse::success(['received' => true]);
    }
}
