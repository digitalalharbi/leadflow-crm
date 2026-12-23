<?php

namespace App\Jobs;

use App\Domain\Integrations\MetaOAuth;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\LeadSourceEvent;
use App\Models\Tenant;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Leads\LeadIngestionService;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One lead Meta told us about: find whose Page it is, read the lead, ingest it.
 *
 * A job rather than work inside the callback: Meta wants its answer in seconds and retries a slow
 * one, and reading a lead is a second network call to Meta.
 *
 * A notification carries an id and nothing else — no name, no phone. The lead itself has to be
 * fetched, with the Page's own token.
 */
class ProcessMetaLeadgen implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    /** Graph error codes that mean the token is dead, so retrying only repeats the refusal. */
    private const DEAD_TOKEN = [190, 102, 10, 200];

    public function __construct(
        private readonly string $pageId,
        private readonly string $leadgenId,
        private readonly ?string $formId = null,
    ) {}

    public function handle(MetaOAuth $oauth, ProviderRegistry $providers, LeadIngestionService $ingestion, TenantContext $context): void
    {
        // Ids come from a signed body, but they are still put into a URL; digits only.
        if (! ctype_digit($this->pageId) || ! ctype_digit($this->leadgenId)) {
            return;
        }

        $matches = $context->withoutScope(fn () => Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::Meta->value)
            ->where('status', Integration::CONNECTED)
            ->where('is_active', true)
            ->whereRaw("config->'page_ids' @> ?::jsonb", [json_encode([$this->pageId])])
            ->get());

        // A Page is claimed by one workspace (MetaOAuth::store). Two matches would mean a lead
        // with two possible owners, and the safe answer to that is neither.
        if ($matches->count() !== 1) {
            Log::info('meta.leadgen_unrouted', ['page' => $this->pageId, 'matches' => $matches->count()]);

            return;
        }

        $integration = $matches->first();
        $tenant = Tenant::find($integration->tenant_id);

        if (! $tenant || ! $tenant->is_active) {
            return;
        }

        $already = LeadSourceEvent::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('provider', IntegrationProvider::Meta->value)
            ->where('provider_lead_id', $this->leadgenId)
            ->exists();

        // Meta redelivers; a lead we already hold is not a second event.
        if ($already) {
            return;
        }

        $token = $integration->credentials['page_tokens'][$this->pageId] ?? null;

        if (blank($token)) {
            return;
        }

        try {
            $lead = $oauth->lead($this->leadgenId, $token);
        } catch (RuntimeException $e) {
            if (in_array($e->getCode(), self::DEAD_TOKEN, true)) {
                $context->withTenant($tenant, fn () => $integration->forceFill([
                    'status' => Integration::ERROR,
                    'last_error' => 'The Meta connection was refused. Connect it again.',
                ])->save());

                return;
            }

            throw $e; // transient: let the queue try again
        }

        $lead['form_id'] ??= $this->formId;
        $lead['page_id'] = $this->pageId;

        $incoming = $providers->get(IntegrationProvider::Meta->value)->toIncomingLead($lead, $integration);
        $outcome = $ingestion->ingest($tenant, $incoming);

        if ($outcome->wasAccepted()) {
            $context->withTenant($tenant, function () use ($integration) {
                $integration->increment('leads_received');
                $integration->forceFill(['last_synced_at' => now(), 'last_error' => null])->saveQuietly();
            });
        }
    }

    /**
     * A lead Meta told us about and we could not read: it is not in the CRM. The connection says so, the admins are told
     * once a day, and the trail keeps the lead's id at Meta so it can be fetched by hand — never the lead itself.
     */
    public function failed(?Throwable $e): void
    {
        $matches = Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::Meta->value)
            ->where('is_active', true)
            ->whereRaw("config->'page_ids' @> ?::jsonb", [json_encode([$this->pageId])])
            ->get();

        if ($matches->count() !== 1) {
            JobFailures::record(null, 'ProcessMetaLeadgen', $e);

            return;
        }

        $integration = $matches->first();
        $integration->forceFill(['last_error' => 'A lead from Meta could not be read, so it was not added. Check the connection.'])->saveQuietly();

        JobFailures::record($integration->tenant_id, 'ProcessMetaLeadgen', $e, $integration, ['leadgen_id' => $this->leadgenId]);
        ImportantAlerts::integrationFailure((int) $integration->tenant_id, 'lead_intake_failed', 'meta:'.$integration->id, ['provider_name' => 'Meta']);
    }
}
