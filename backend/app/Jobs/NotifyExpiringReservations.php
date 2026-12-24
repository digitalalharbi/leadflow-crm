<?php

namespace App\Jobs;

use App\Domain\Notifications\AlertGate;
use App\Domain\Notifications\ImportantAlerts;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Tells the owner of a customer and the managers, inside the product, that a unit's hold is about to lapse: a few hours
 * before, while there is still time to extend it or let the unit go. One workspace per job.
 *
 * Once per hold AND per expiry time: extending a hold moves its end, so the next warning is a new fact and is sent; a
 * retry or a second run of the same hour says nothing twice. Internal alert only: nothing is sent to the customer.
 */
class NotifyExpiringReservations implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** How far ahead of the end the warning goes out. */
    public const WARN_HOURS = 6;

    public int $tries = 2;

    public function __construct(public int $tenantId) {}

    public function handle(TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::query()->find($this->tenantId));

        if ($tenant === null) {
            return;
        }

        $context->withTenant($tenant, function () {
            Reservation::query()->with('lead')->where('status', 'pending')->whereNotNull('expires_at')
                ->whereBetween('expires_at', [now(), now()->addHours(self::WARN_HOURS)])
                ->orderBy('expires_at')->limit(500)->get()
                ->each(function (Reservation $reservation) {
                    if ($reservation->lead && AlertGate::once("reservation-expiring-soon:{$reservation->id}:{$reservation->expires_at->timestamp}")) {
                        ImportantAlerts::aboutLead('reservation_expiring_soon', $reservation->lead, ['hours' => max(1, (int) ceil(now()->diffInMinutes($reservation->expires_at) / 60))], true);
                    }
                });
        });
    }

    /** Nobody was warned and the hold may lapse unseen: the workspace's trail says so, with no customer detail. */
    public function failed(?Throwable $e): void
    {
        JobFailures::record($this->tenantId, 'NotifyExpiringReservations', $e);
    }
}
