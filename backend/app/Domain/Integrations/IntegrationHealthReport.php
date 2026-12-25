<?php

namespace App\Domain\Integrations;

use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Messaging\ChannelHealth;
use App\Enums\IntegrationProvider;
use App\Models\AdConnection;
use App\Models\Call;
use App\Models\Integration;
use App\Models\LeadMessage;
use App\Models\LeadSourceEvent;
use App\Models\RepositoryWebhookDelivery;
use App\Models\SheetSyncRun;
use App\Models\WhatsappEvent;
use App\Services\Email\EmailManager;
use App\Services\Integrations\ApprovedCredentials;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Whatsapp\WhatsappManager;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which integrations have ever actually worked.
 *
 * The distinction this exists for: **implemented** and **externally verified**
 * are not the same claim, and a product that shows them as one will eventually
 * tell somebody a channel is ready when nobody has ever sent anything through
 * it. Every adapter here has tests; tests prove the code does what we think
 * when the other end behaves as we think. They cannot prove the other end
 * exists.
 *
 * So verification is computed from evidence rather than asserted: a provider is
 * externally verified when something real has come through it — a lead with
 * that provider's own id on it, a sheet row imported, a WhatsApp delivery
 * receipt, a signed GitHub delivery. Not when the code was written, and not
 * when a credential was pasted in.
 */
class IntegrationHealthReport
{
    public const IMPLEMENTED = 'implemented';

    public const EXTERNALLY_VERIFIED = 'externally_verified';

    /** @var array<int|string,Collection<string,Integration>> the workspace's integrations, read once per workspace and never shared between two */
    private array $integrations = [];

    private function integration(string $provider): ?Integration
    {
        $tenant = app(TenantContext::class)->get()?->id ?? 'none';
        $this->integrations[$tenant] ??= Integration::query()->get()->keyBy(fn (Integration $i) => $i->provider instanceof \BackedEnum ? $i->provider->value : (string) $i->provider);

        return $this->integrations[$tenant]->get($provider);
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        $state = new IntegrationState;

        return array_map(function (array $row) use ($state) {
            $row['state'] = $state->resolve($row, $this->hasCredentials($row));

            return $row;
        }, array_merge(
            $this->leadSources(),
            [$this->sheets(), $this->whatsapp(), $this->email(), $this->mailbox(), $this->calls(), $this->github()],
        ));
    }

    /**
     * Whether the workspace has entered what this integration needs.
     *
     * Per integration, because "has an integration row" is true of every one of
     * them from the day the workspace is provisioned, and "configured" meant
     * three different things across the rows. This asks the question each
     * integration itself asks before it will send.
     */
    private function hasCredentials(array $row): bool
    {
        return match ($row['key']) {
            'google_sheets' => (bool) $row['connected'],
            'whatsapp' => app(WhatsappManager::class)->isLive(app(WhatsappManager::class)->integration()),
            'calls' => (bool) $row['configured'],
            'email' => (bool) $row['configured'],
            'mailbox' => (bool) $row['connected'],
            'github' => (bool) $row['connected'],
            default => (bool) $row['configured'],
        };
    }

    /**
     * The ad platforms and the generic webhook.
     *
     * Evidence is a `LeadSourceEvent` carrying that provider: a real arrival,
     * recorded at the moment it was ingested. Credentials being present proves
     * only that somebody typed them.
     */
    private function leadSources(): array
    {
        $providers = [
            IntegrationProvider::Meta,
            IntegrationProvider::TikTok,
            IntegrationProvider::GoogleAds,
            IntegrationProvider::Snapchat,
            IntegrationProvider::LinkedIn,
            IntegrationProvider::X,
            IntegrationProvider::GenericWebhook,
        ];

        $rows = [];

        // The latest arrival of every provider in one pass, not one query for each.
        $lastEvents = LeadSourceEvent::query()
            ->selectRaw('provider, max(received_at) as received_at')
            ->groupBy('provider')
            ->get()
            ->keyBy('provider');

        foreach ($providers as $provider) {
            $integration = $this->integration($provider->value);

            $lastEvent = $lastEvents->get($provider->value);

            $configured = $integration !== null && $integration->configuredCredentialKeys() !== [];

            $rows[] = [
                'key' => $provider->value,
                'kind' => 'lead_source',
                'connected' => $integration !== null && $integration->status === Integration::CONNECTED,
                'configured' => $configured,
                'last_event_at' => $lastEvent?->received_at?->toIso8601String(),
                'last_sync_at' => $integration?->last_synced_at?->toIso8601String(),
                'last_error' => $integration?->last_error,
                'events' => (int) ($integration?->leads_received ?? 0),
                'next_sync_at' => $this->nextPull($provider, $integration)?->toIso8601String(),
                // The source refused the credential itself: only connecting again helps.
                'needs_reconnect' => ($integration !== null && $integration->status === Integration::ERROR) || $this->approvalNeedsReconnect($integration),
                // How this one arrives, which is what a reader needs to know
                // before asking why nothing has.
                'flow' => $provider === IntegrationProvider::GoogleAds ? 'pull' : 'webhook',
                /*
                 * An event proves the platform only if the workspace holds what
                 * the platform needs to send one. Without credentials the event
                 * was posted by hand, by the demo button or by a test — real in
                 * shape and not from the platform — and that is sandbox
                 * evidence, which the state ladder reports separately. The
                 * generic webhook is the workspace's own systems and needs none.
                 */
                'verification' => $lastEvent && ($provider === IntegrationProvider::GenericWebhook || $configured)
                    ? self::EXTERNALLY_VERIFIED
                    : self::IMPLEMENTED,
                'blocker' => match (true) {
                    $lastEvent !== null && ($provider === IntegrationProvider::GenericWebhook || $configured) => null,
                    $integration === null || $integration->configuredCredentialKeys() === [] => 'credentials_missing',
                    default => 'awaiting_first_event',
                },
            ];
        }

        return $rows;
    }

    /** A source that borrows an approved ad account's token is as dead as that approval. */
    private function approvalNeedsReconnect(?Integration $integration): bool
    {
        if ($integration === null || ($integration->config['via'] ?? null) !== 'ads') {
            return false;
        }

        $platform = $integration->provider instanceof \BackedEnum ? $integration->provider->value : (string) $integration->provider;

        return AdConnection::query()->where('platform', $platform)->where('is_active', true)->first()?->setting('needs_reconnect') === true;
    }

    /** When this source is next asked: after its back-off, else the next five-minute round. Null if it is not asked. */
    private function nextPull(IntegrationProvider $provider, ?Integration $integration): ?CarbonInterface
    {
        $registry = app(ProviderRegistry::class);

        if ($integration === null || ! $integration->is_active || ! $registry->has($provider)) {
            return null;
        }

        $source = $registry->get($provider);

        if (! $source->pullsLeads() || ! $source->isConfigured(app(ApprovedCredentials::class)->resolved($integration))) {
            return null;
        }

        $round = now()->startOfMinute()->addMinutes(5 - now()->minute % 5);

        return $integration->next_attempt_at?->greaterThan($round) ? $integration->next_attempt_at : $round;
    }

    /** Evidence: a sync that finished having actually read rows. */
    private function sheets(): array
    {
        $connection = $this->integration(IntegrationProvider::GoogleSheets->value);

        $lastRun = SheetSyncRun::where('status', SheetSyncRun::COMPLETED)
            ->where('rows_seen', '>', 0)
            ->latest('started_at')
            ->first();

        return [
            'key' => 'google_sheets',
            'kind' => 'lead_source',
            'connected' => filled($connection?->credentials['refresh_token'] ?? null),
            'configured' => filled(config('integrations.google_sheets.client_id')),
            'last_event_at' => $lastRun?->started_at?->toIso8601String(),
            'last_sync_at' => SheetSyncRun::max('started_at'),
            'last_error' => $connection?->last_error,
            'events' => (int) SheetSyncRun::sum('imported'),
            'flow' => 'pull',
            'verification' => $lastRun ? self::EXTERNALLY_VERIFIED : self::IMPLEMENTED,
            /*
             * Three reasons with one symptom, kept apart because they are three
             * different people's jobs: the platform has no OAuth client (ours),
             * the workspace has not completed the grant (theirs), or it has and
             * nothing has synced yet (nobody's — wait).
             */
            'blocker' => match (true) {
                $lastRun !== null => null,
                blank(config('integrations.google_sheets.client_id')) => 'platform_not_configured',
                blank($connection?->credentials['refresh_token'] ?? null) => 'not_connected',
                default => 'awaiting_first_event',
            },
        ];
    }

    /**
     * Evidence: an inbound event from Meta, or a message that reached a phone.
     *
     * A message we sent and never heard about again proves our end works and
     * nothing else — it is the delivery receipt that proves the channel.
     */
    /** What the last real sends say about the channel; the same reading automation and campaigns stop on. */
    private function sendHealth(string $channel): array
    {
        return app(ChannelHealth::class)->read($channel);
    }

    private function whatsapp(): array
    {
        $integration = $this->integration(IntegrationProvider::Whatsapp->value);

        $live = filled($integration?->credentials['access_token'] ?? null)
            && filled($integration?->config['phone_number_id'] ?? null);

        /*
         * Evidence counts only from a workspace that can actually reach Meta.
         *
         * The mock provider mints delivery receipts of its own, and the E2E
         * fixtures post signed webhooks to a workspace that has an app secret
         * and no access token — both of which wrote rows this report used to
         * read as proof. A workspace with no live credentials has never spoken
         * to Meta, whatever its tables say, so the question is settled before
         * the tables are asked.
         */
        $inbound = $live ? WhatsappEvent::latest('id')->first() : null;

        $delivered = $live
            ? LeadMessage::where('channel', 'whatsapp')
                ->where('provider', 'whatsapp_cloud')
                ->whereIn('status', ['delivered', 'read'])
                ->latest('id')
                ->first()
            : null;

        $evidence = $inbound ?? $delivered;

        return [
            'key' => 'whatsapp',
            'kind' => 'messaging',
            'connected' => filled($integration?->credentials['access_token'] ?? null),
            'configured' => $integration !== null,
            'last_event_at' => $evidence?->created_at?->toIso8601String(),
            'last_sync_at' => $integration?->last_synced_at?->toIso8601String(),
            'last_error' => $integration?->last_error,
            'events' => (int) LeadMessage::where('channel', 'whatsapp')->count(),
            'flow' => 'webhook',
            'send' => $this->sendHealth('whatsapp'),
            'verification' => $evidence ? self::EXTERNALLY_VERIFIED : self::IMPLEMENTED,
            'blocker' => $evidence ? null : ($live ? 'awaiting_first_event' : 'credentials_missing'),
        ];
    }

    /**
     * Evidence: a customer's own mail client fetched something from a message
     * we sent over the workspace's real mail server.
     *
     * The server accepting a message proves the credentials; it does not prove
     * the mail arrived anywhere, because a message accepted and then dropped
     * looks identical. An open or a click is somebody's software saying it did.
     * It counts only from `smtp` or `platform`: the log and array transports
     * produce messages and no recipients, so anything they "sent" is sandbox.
     */
    private function email(): array
    {
        $manager = app(EmailManager::class);
        $integration = $manager->integration();
        $live = $manager->isLive($integration);

        $heard = LeadMessage::where('channel', 'email')
            ->whereIn('provider', ['smtp', 'platform', 'gmail', 'outlook'])
            ->whereNotNull('read_at')
            ->latest('read_at')
            ->first();

        return [
            'key' => 'email',
            'kind' => 'messaging',
            'connected' => $integration?->status === Integration::CONNECTED,
            'configured' => $live,
            'last_event_at' => $heard?->read_at?->toIso8601String(),
            'last_sync_at' => null,
            'last_error' => $integration?->last_error,
            'events' => (int) LeadMessage::where('channel', 'email')->count(),
            'flow' => 'outbound',
            'send' => $this->sendHealth('email'),
            'verification' => $heard ? self::EXTERNALLY_VERIFIED : self::IMPLEMENTED,
            'blocker' => match (true) {
                $heard !== null => null,
                ! $live && $manager->provider() === 'mock' => 'credentials_missing',
                default => 'awaiting_first_event',
            },
        ];
    }

    /**
     * The workspace's own Gmail or Outlook account.
     *
     * Evidence is a customer's reply that the sync read out of the real mailbox and matched to a lead of this
     * workspace, or an email we sent through it that the customer's client opened. The provider accepting a test
     * message proves the grant and our code; it does not prove a customer is on the other end.
     */
    private function mailbox(): array
    {
        // A workspace may hold several mailboxes; the one that counts is a connected one, the shared one before a person's own.
        $connection = Integration::whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])->orderBy('id')->get()
            ->sortBy(fn (Integration $i) => [Mailbox::usable($i) ? 0 : 1, Mailbox::isPersonal($i) ? 1 : 0, $i->id])
            ->first();

        $provider = $connection !== null ? Mailbox::providerOf($connection) : null;
        $linked = filled($connection?->credentials['refresh_token'] ?? null);

        $reply = $linked ? LeadMessage::where('channel', 'email')->where('direction', 'inbound')->where('provider', $provider)->latest('id')->first() : null;
        $opened = $linked ? LeadMessage::where('channel', 'email')->where('provider', $provider)->whereNotNull('read_at')->latest('read_at')->first() : null;
        $evidence = $reply?->created_at ?? $opened?->read_at;
        $reconnect = Mailbox::needsReconnect($connection);

        return [
            'key' => 'mailbox',
            'kind' => 'messaging',
            'connected' => $linked && $connection->status === Integration::CONNECTED,
            'configured' => $linked,
            'last_event_at' => $evidence?->toIso8601String(),
            'last_sync_at' => $connection?->last_synced_at?->toIso8601String(),
            'last_error' => $connection?->last_error,
            'events' => $linked ? (int) LeadMessage::where('channel', 'email')->where('provider', $provider)->count() : 0,
            'flow' => 'outbound',
            'needs_reconnect' => $reconnect,
            'verification' => $evidence ? self::EXTERNALLY_VERIFIED : self::IMPLEMENTED,
            'blocker' => match (true) {
                $evidence !== null => null,
                $reconnect => 'needs_reconnect',
                ! $linked && blank(config('integrations.mailbox_google.client_id')) && blank(config('integrations.mailbox_microsoft.client_id')) => 'platform_not_configured',
                ! $linked => 'not_connected',
                default => 'awaiting_first_event',
            },
        ];
    }

    /**
     * Calls are the one row that is honest by construction.
     *
     * The only provider registered places no calls, so there is nothing to
     * verify externally and the row says so rather than reporting a channel
     * that works. A connected provider would be evidenced by a call that
     * carries its id.
     */
    private function calls(): array
    {
        $configured = $this->integration(IntegrationProvider::TwilioVoice->value);

        /*
         * Evidence is a call the provider itself reported on: it has an
         * external id, and it reached a state only a provider could put it in.
         * A row with provider `twilio` that never left `initiated` proves the
         * request was sent and nothing more.
         */
        $provider = Call::whereNot('provider', 'manual')
            ->whereNotNull('external_id')
            ->whereIn('status', [Call::ANSWERED, Call::COMPLETED, Call::NO_ANSWER])
            ->latest('id')
            ->first();

        return [
            'key' => 'calls',
            'kind' => 'telephony',
            'connected' => $configured?->status === Integration::CONNECTED,
            'configured' => filled($configured?->credentials['account_sid'] ?? null),
            'last_event_at' => $provider?->started_at?->toIso8601String(),
            'last_sync_at' => null,
            'last_error' => null,
            'events' => (int) Call::count(),
            'flow' => $configured?->status === Integration::CONNECTED ? 'webhook' : 'manual',
            // Without a provider this is not "implemented but unproven" — it is
            // the product telling you the rep dials, which is a different state
            // and deserves its own word.
            // `manual_only` is a fact about the product, not a stage of
            // progress: with no telephony account the rep dials, and that is
            // not "unverified" — it is a different arrangement.
            'verification' => $provider
                ? self::EXTERNALLY_VERIFIED
                : (filled($configured?->credentials['account_sid'] ?? null) ? self::IMPLEMENTED : 'manual_only'),
            'blocker' => match (true) {
                $provider !== null => null,
                blank($configured?->credentials['account_sid'] ?? null) => 'no_provider_selected',
                $configured->status !== Integration::CONNECTED => 'credentials_missing',
                default => 'awaiting_first_event',
            },
        ];
    }

    /** Evidence: a delivery that arrived, verified its signature and was processed. */
    private function github(): array
    {
        $connection = $this->integration(IntegrationProvider::GitHub->value);

        $delivery = RepositoryWebhookDelivery::where('signature_valid', true)
            ->where('status', RepositoryWebhookDelivery::PROCESSED)
            ->latest('received_at')
            ->first();

        return [
            'key' => 'github',
            'kind' => 'development',
            'connected' => filled($connection?->credentials['access_token'] ?? null),
            'configured' => $connection !== null,
            'last_event_at' => $delivery?->received_at?->toIso8601String(),
            'last_sync_at' => $connection?->last_synced_at?->toIso8601String(),
            'last_error' => $connection?->last_error,
            'events' => (int) RepositoryWebhookDelivery::where('signature_valid', true)->count(),
            'flow' => 'webhook',
            'verification' => $delivery ? self::EXTERNALLY_VERIFIED : self::IMPLEMENTED,
            'blocker' => match (true) {
                $delivery !== null => null,
                blank($connection?->credentials['access_token'] ?? null) => 'credentials_missing',
                default => 'awaiting_first_event',
            },
        ];
    }
}
