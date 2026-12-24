<?php

namespace App\Console\Commands;

use App\Jobs\NotifyExpiringReservations;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class WarnExpiringReservations extends Command
{
    protected $signature = 'leadflow:warn-expiring-reservations';

    protected $description = 'Warn the people who can act that a hold is about to lapse, hours before it does';

    public function handle(TenantContext $context): int
    {
        $queued = 0;

        $context->withoutScope(fn () => Tenant::where('is_active', true)->get())->each(function (Tenant $tenant) use ($context, &$queued) {
            // Only workspaces with a hold ending inside the window get a job: the rest cost one indexed read.
            $due = $context->withoutScope(fn () => Reservation::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('status', 'pending')
                ->whereBetween('expires_at', [now(), now()->addHours(NotifyExpiringReservations::WARN_HOURS)])->exists());

            if ($due) {
                NotifyExpiringReservations::dispatch($tenant->id);
                $queued++;
            }
        });

        $this->info("Expiry warnings queued for {$queued} workspaces.");

        return self::SUCCESS;
    }
}
