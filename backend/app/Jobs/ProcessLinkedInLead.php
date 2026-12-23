<?php

namespace App\Jobs;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\LeadSourceEvent;
use App\Models\Tenant;
use App\Services\Integrations\ApprovedCredentials;
use App\Services\Integrations\Providers\LinkedInLeadProvider;
use App\Services\Leads\LeadIngestionService;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One lead LinkedIn told us about: find whose sponsored account it is, read the response, ingest it.
 *
 * The notification is signed but names only an account and a response id. An account claimed by two workspaces has no
 * single owner, so the safe answer is neither (the same rule as a Meta Page).
 */
class ProcessLinkedInLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [30, 120, 600];

    public function __construct(private readonly string $accountId, private readonly string $responseId) {}

    public function handle(ApprovedCredentials $approved, LinkedInLeadProvider $provider, LeadIngestionService $ingestion, TenantContext $context): void
    {
        $matches = $context->withoutScope(fn () => Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::LinkedIn->value)
            ->where('is_active', true)
            ->get()
            ->filter(fn (Integration $i) => (string) ($i->credentials['account_id'] ?? '') === $this->accountId)
            ->values());

        if ($matches->count() !== 1) {
            Log::info('linkedin.lead_unrouted', ['matches' => $matches->count()]);

            return;
        }

        $integration = $matches->first();
        $tenant = Tenant::find($integration->tenant_id);

        if (! $tenant || ! $tenant->is_active) {
            return;
        }

        $already = LeadSourceEvent::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)->where('provider', IntegrationProvider::LinkedIn->value)->where('provider_lead_id', $this->responseId)->exists();

        // LinkedIn may deliver twice; a lead we hold is not a second event.
        if ($already) {
            return;
        }

        $context->withTenant($tenant, function () use ($approved, $provider, $ingestion, $integration, $tenant) {
            $resolved = $approved->resolved($integration);

            try {
                $row = $provider->fetchOne($resolved, $this->responseId);
            } catch (RuntimeException $e) {
                if (in_array($e->getCode(), [401, 403], true)) {
                    $integration->forceFill(['status' => Integration::ERROR, 'last_error' => 'LinkedIn refused the token. Connect it again.'])->save();

                    return;
                }

                throw $e; // transient: let the queue try again
            }

            if ($row === null) {
                return;
            }

            $outcome = $ingestion->ingest($tenant, $provider->toIncomingLead($row, $integration));

            if ($outcome->wasAccepted()) {
                $integration->increment('leads_received');
                $integration->forceFill(['last_synced_at' => now(), 'last_error' => null])->saveQuietly();
            }
        });
    }

    /**
     * A lead LinkedIn told us about and we could not read. The account may belong to one workspace: then its connection says so
     * and the trail records it with the response id (never the lead); otherwise it is only logged.
     */
    public function failed(?Throwable $e): void
    {
        $matches = Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::LinkedIn->value)->where('is_active', true)->get()
            ->filter(fn (Integration $i) => (string) ($i->credentials['account_id'] ?? '') === $this->accountId)->values();

        if ($matches->count() !== 1) {
            JobFailures::record(null, 'ProcessLinkedInLead', $e);

            return;
        }

        $integration = $matches->first();
        $integration->forceFill(['last_error' => 'A lead from LinkedIn could not be read, so it was not added. Check the connection.'])->saveQuietly();

        JobFailures::record($integration->tenant_id, 'ProcessLinkedInLead', $e, $integration, ['response_id' => $this->responseId]);
    }
}
