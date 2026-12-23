<?php

namespace App\Console\Commands;

use App\Domain\Campaigns\AdTokenLifecycle;
use App\Models\AdConnection;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/** Renews approved ad accounts' access tokens before they end, one workspace at a time. */
class RefreshAdTokens extends Command
{
    protected $signature = 'leadflow:refresh-ad-tokens';

    protected $description = 'Renew ad platform access tokens that are about to end';

    public function handle(AdTokenLifecycle $lifecycle, TenantContext $context): int
    {
        $count = array_fill_keys([AdTokenLifecycle::OK, AdTokenLifecycle::REFUSED, AdTokenLifecycle::UNAVAILABLE, AdTokenLifecycle::SKIPPED], 0);

        $context->withoutScope(fn () => Tenant::where('is_active', true)->get())->each(function (Tenant $tenant) use ($context, $lifecycle, &$count) {
            try {
                $context->withTenant($tenant, function () use ($lifecycle, &$count) {
                    foreach (AdConnection::query()->where('is_active', true)->whereIn('platform', ['snapchat', 'linkedin'])->get() as $connection) {
                        // Already flagged: only a new approval helps, and asking again would just repeat the refusal.
                        if ($connection->setting('needs_reconnect') === true || ! $lifecycle->due($connection)) {
                            continue;
                        }

                        $count[$lifecycle->refresh($connection)]++;
                    }
                });
            } catch (Throwable $e) {
                // One workspace must not stop the rest.
                report($e);
            }
        });

        $this->info(sprintf('Ad tokens: %d renewed, %d refused, %d unavailable.', $count[AdTokenLifecycle::OK], $count[AdTokenLifecycle::REFUSED], $count[AdTokenLifecycle::UNAVAILABLE]));

        return self::SUCCESS;
    }
}
