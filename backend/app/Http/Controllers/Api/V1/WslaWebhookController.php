<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\IntegrationProvider;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessWslaEvent;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\WhatsappEvent;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\Wsla\SampleScrubber;
use App\Services\Whatsapp\Wsla\WslaEventKind;
use App\Services\Whatsapp\Wsla\WslaParserRegistry;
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
 * endpoint never guesses. It does two things:
 *
 *  1. keeps a SCRUBBED sample of the delivery (shape only: no person, no text, no token, no header value, no part of the
 *     address) for a short time, for the live test and for whoever writes the parser — see SampleScrubber;
 *  2. offers the body to the registered parsers. TODAY THERE ARE NONE, so every delivery is quarantined as `unknown` and
 *     touches no lead. When a parser exists, what it understands goes to the pipeline as a normalized event.
 */
class WslaWebhookController extends Controller
{
    /** Events taken from one delivery; a provider batching more than this is not one we understand. */
    private const MAX_EVENTS = 100;

    public function __construct(
        private WhatsappManager $manager,
        private TenantContext $context,
        private SampleScrubber $scrubber,
        private WslaParserRegistry $parsers,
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

            return $this->answer(ApiResponse::error('Not found.', null, 404));
        }

        $raw = $request->getContent();

        if (strlen($raw) > (int) config('integrations.webhooks.max_body_bytes')) {
            return $this->answer(ApiResponse::error('Payload too large.', null, 413));
        }

        $decoded = json_decode($raw, true);
        $events = is_array($decoded) ? $this->parsers->parse($decoded) : [];
        $understood = array_values(array_filter($events, fn ($e) => $e->kind !== WslaEventKind::Unknown && $e->isActionable()));

        $detail = json_encode([
            'method' => $request->method(),
            'content_type' => Str::before((string) $request->header('Content-Type'), ';'),
            // Names only. A header's value can carry a token or an address; its presence is all a parser author needs.
            'header_names' => SampleScrubber::headerNames($request->headers->all()),
            'events' => count($understood),
        ], JSON_UNESCAPED_UNICODE);

        $tenant = Tenant::query()->find($integration->tenant_id);

        $this->context->withTenant($tenant, function () use ($integration, $decoded, $raw, $detail, $understood) {
            WhatsappEvent::create([
                'integration_id' => $integration->id,
                'event_id' => (string) Str::uuid(),
                'event_type' => WhatsappEvent::TYPE_WSLA_CAPTURE,
                // `quarantined`: nothing understood this body, so nothing was done with it.
                'outcome' => $understood === [] ? 'quarantined' : 'parsed',
                'detail' => $detail,
                'payload' => is_array($decoded) ? $this->scrubber->scrub($decoded) : $this->scrubber->opaque($raw),
            ]);

            $max = (int) config('retention.wsla_capture_max');
            $cutoff = WhatsappEvent::query()
                ->where('integration_id', $integration->id)
                ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)
                ->orderByDesc('id')
                ->skip($max)
                ->value('id');

            if ($cutoff) {
                WhatsappEvent::query()
                    ->where('integration_id', $integration->id)
                    ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)
                    ->where('id', '<=', $cutoff)
                    ->delete();
            }
        });

        foreach (array_slice($understood, 0, self::MAX_EVENTS) as $event) {
            ProcessWslaEvent::dispatch($integration->id, $event->toArray());
        }

        // Answered at once and nothing processed inline: WSLA's own retry
        // behaviour is undocumented, and a slow answer is the likelier way to
        // trigger one.
        return $this->answer(ApiResponse::success(['received' => true]));
    }

    /** Nothing about this address may be cached or indexed by anything between WSLA and us. */
    private function answer($response)
    {
        return $response->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
