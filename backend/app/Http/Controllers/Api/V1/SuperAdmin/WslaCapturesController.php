<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Tenant;
use App\Models\WhatsappEvent;
use App\Models\WslaEvent;
use App\Services\Whatsapp\Wsla\WslaParserRegistry;
use App\Support\ApiResponse;
use App\Support\TenantContext;

/**
 * What WSLA's webhook sent, scrubbed, for the platform owner ONLY. A workspace never reads it: even a scrubbed sample is the
 * provider's wire format, and it is the platform owner who talks to WSLA support and writes the parser.
 */
class WslaCapturesController extends Controller
{
    public function __construct(private TenantContext $context) {}

    public function index()
    {
        return ApiResponse::success($this->context->withoutScope(function () {
            $integrations = Integration::query()->whereIn('id', WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->select('integration_id'))->get(['id', 'uuid', 'tenant_id'])->keyBy('id');
            $tenants = Tenant::query()->whereIn('id', $integrations->pluck('tenant_id'))->get(['id', 'uuid', 'name'])->keyBy('id');

            return [
                // Said plainly so a screen never implies a parser exists.
                'parsers_registered' => app(WslaParserRegistry::class)->hasParsers(),
                'retention_hours' => (int) config('retention.wsla_capture_hours'),
                'waiting_for_assignment' => WslaEvent::query()->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->count(),
                'captures' => WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->latest('id')->limit(50)->get()
                    ->map(function (WhatsappEvent $e) use ($integrations, $tenants) {
                        $integration = $integrations->get($e->integration_id);

                        return [
                            'received_at' => $e->created_at?->toIso8601String(),
                            'workspace' => $tenants->get($integration?->tenant_id)?->name,
                            'integration' => $integration?->uuid,
                            'outcome' => $e->outcome,
                            'detail' => json_decode((string) $e->detail, true),
                            'sample' => $e->payload,
                        ];
                    })->values(),
            ];
        }));
    }

    /** Empties the captures now, without waiting for the hourly purge. */
    public function purge()
    {
        $count = $this->context->withoutScope(fn () => WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->delete());

        return ApiResponse::success(['purged' => $count]);
    }
}
