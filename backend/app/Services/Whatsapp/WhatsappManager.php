<?php

namespace App\Services\Whatsapp;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\LeadMessage;
use App\Support\TenantContext;

/**
 * Finds a tenant's WhatsApp integration and the provider that should serve it.
 *
 * The choice is made from what the integration actually holds, not from a
 * global switch: a workspace with real credentials talks to Meta, one without
 * talks to the mock, and both can exist in the same deployment. Production
 * never falls back to the mock — a message a customer thinks was sent, but
 * never left the building, is worse than a visible failure.
 */
class WhatsappManager
{
    public function __construct(
        private TenantContext $context,
        private WhatsappProviderRegistry $registry,
    ) {}

    /** The current tenant's WhatsApp integration, if one has been created. */
    public function integration(): ?Integration
    {
        return Integration::query()
            ->where('provider', IntegrationProvider::Whatsapp)
            ->first();
    }

    /**
     * The connection that sent (or will send) this message, read under the current tenant's scope.
     *
     * A message carries the connection it was written for. A status question, a retry or a review goes to that one: if
     * it is gone or belongs to another workspace the answer is null, and nothing falls back to today's connection.
     * Only a message that predates the column (no `integration_id`) uses the workspace's current one.
     */
    public function integrationFor(LeadMessage $message): ?Integration
    {
        if ($message->integration_id === null) {
            return $this->integration();
        }

        return Integration::query()
            ->where('provider', IntegrationProvider::Whatsapp)
            ->whereKey($message->integration_id)
            ->first();
    }

    /**
     * Route an inbound delivery to its tenant by the phone number it arrived on.
     *
     * Ordered, and active-only. A unique index now makes two workspaces holding
     * the same number impossible, but an unordered `first()` over a duplicate
     * would have let Postgres decide whose customer messages landed where — and
     * "it cannot happen" is not a reason to write a query that would be wrong
     * if it did.
     */
    public function integrationForPhoneNumberId(string $phoneNumberId): ?Integration
    {
        return $this->context->withoutScope(
            fn () => Integration::query()
                ->where('provider', IntegrationProvider::Whatsapp)
                ->where('is_active', true)
                ->whereRaw("config->>'phone_number_id' = ?", [$phoneNumberId])
                ->orderBy('id')
                ->first()
        );
    }

    public function providerFor(Integration $integration): WhatsappProviderInterface
    {
        return $this->registry->adapter($this->registry->keyFor($integration, $this->isLive($integration)));
    }

    /** What the workspace's WhatsApp is, can do and is waiting for: provider, state and capability flags. */
    public function describe(?Integration $integration = null): array
    {
        $integration ??= $this->integration();

        return $this->registry->describe($integration, $this->isLive($integration), $this->canSend($integration))
            + ['channel_state' => $this->channelState($integration)];
    }

    /** not_configured · awaiting_approval · connection_tested · ready_to_send · receive_tested · failed */
    public function channelState(?Integration $integration = null): string
    {
        $integration ??= $this->integration();

        return ChannelState::of($integration, $this->isLive($integration));
    }

    public function registry(): WhatsappProviderRegistry
    {
        return $this->registry;
    }

    /**
     * Whether this workspace sends through WSLA's official API instead of its
     * own Meta app. A workspace uses exactly one: the choice is on its row.
     */
    public function usesWsla(?Integration $integration): bool
    {
        return ($integration?->config['provider'] ?? null) === 'wsla';
    }

    /**
     * Live means: every credential the Cloud API needs is present. A workspace
     * that has filled in half the form is still "configuration required".
     */
    public function isLive(?Integration $integration): bool
    {
        if ($integration === null) {
            return false;
        }

        $credentials = $integration->credentials ?? [];

        // WSLA holds the number and the Meta app; all we hold is its token.
        if ($this->usesWsla($integration)) {
            return filled($credentials['wsla_token'] ?? null);
        }

        return filled($integration->config['phone_number_id'] ?? null)
            && filled($credentials['access_token'] ?? null);
    }

    /**
     * Whether messages may be sent at all.
     *
     * The mock exists for development and for showing the product, not for
     * pretending a customer was contacted — so anywhere that is not local or
     * test, an unconfigured workspace cannot send. An allow-list, for the same
     * reason as the signature check: a deny-list on the literal string
     * "production" quietly turns "staging" into a place that lies to reps.
     */
    public function canSend(?Integration $integration): bool
    {
        if ($integration === null || $integration->is_active === false) {
            return false;
        }

        return $this->isLive($integration) || app()->environment('local', 'testing');
    }

    public function status(?Integration $integration): string
    {
        return match (true) {
            $integration === null => Integration::NOT_CONNECTED,
            $integration->status === Integration::ERROR => Integration::ERROR,
            $this->isLive($integration) => Integration::CONNECTED,
            default => Integration::CONFIGURATION_REQUIRED,
        };
    }
}
