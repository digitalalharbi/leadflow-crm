<?php

namespace App\Domain\Visits;

use App\Domain\Conversions\ConversionEvent;
use App\Domain\Conversions\ConversionRecorder;
use App\Domain\Leads\OutcomeRecorder;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\RealEstate\SalesTemplate;
use App\Domain\Tracking\EventRecorder;
use App\Domain\Tracking\EventType;
use App\Enums\ActivityType;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Holding a unit for a lead: pending → confirmed → converted (the sale), or cancelled / expired.
 *
 * The unit is held from the moment the reservation is made, so two reps cannot promise the same
 * apartment; it is released when the reservation ends any way but a sale, and becomes sold (or
 * rented) when it converts. A reservation nobody confirms lapses on its own — the hold is a
 * promise with a clock, not a way to take a unit off the market forever.
 */
class ReservationService
{
    public const HOLD_DAYS = 3;

    public const MAX_EXTENSIONS = 3;

    public const MAX_EXTEND_DAYS = 14;

    private const ENDED = ['cancelled', 'expired', 'converted'];

    public function __construct(private ActivityLogger $activities, private OutcomeRecorder $outcomes) {}

    /**
     * One open reservation per lead: asking twice is still holding once.
     *
     * @param  array{amount_minor?:?int, expires_at?:mixed, notes?:?string, decision_reason?:?string}  $data
     */
    public function create(Lead $lead, ?User $actor, ?Property $property = null, array $data = []): Reservation
    {
        $open = Reservation::where('lead_id', $lead->id)->whereIn('status', Reservation::OPEN)->latest('id')->first();

        if ($open) {
            return $open;
        }

        $property ??= $lead->interested_property_id ? Property::find($lead->interested_property_id) : null;

        return DB::transaction(function () use ($lead, $actor, $property, $data) {
            if ($property) {
                // The row is locked for the length of the hold: two reps pressing at once serialise here,
                // and the second one reads what the first one wrote.
                $property = Property::query()->whereKey($property->id)->lockForUpdate()->firstOrFail();

                $heldByOther = Reservation::where('property_id', $property->id)->whereIn('status', Reservation::OPEN)->where('lead_id', '!=', $lead->id)->exists();

                if ($heldByOther || ($property->status !== 'available' && ! ($property->status === 'reserved' && $this->heldFor($property, $lead)))) {
                    // A unit that is not on the market cannot be held for somebody else.
                    throw ValidationException::withMessages(['property_id' => ['This unit is not available.']]);
                }
            }

            $project = ($property?->project_id ?? $lead->project_id) ? Project::find($property?->project_id ?? $lead->project_id) : null;
            $holdDays = SalesTemplate::active($project) ? (int) SalesTemplate::config($project)['hold_days'] : self::HOLD_DAYS;

            try {
                $reservation = $this->hold($lead, $actor, $property, $data, $holdDays);
            } catch (UniqueConstraintViolationException) {
                // The database said what the lock above should already have: somebody else holds this unit.
                throw ValidationException::withMessages(['property_id' => ['This unit is not available.']]);
            }

            return $reservation;
        });
    }

    /** @param  array{amount_minor?:?int, expires_at?:mixed, notes?:?string}  $data */
    private function hold(Lead $lead, ?User $actor, ?Property $property, array $data, int $holdDays): Reservation
    {
        return DB::transaction(function () use ($lead, $actor, $property, $data, $holdDays) {
            $reservation = Reservation::create([
                'lead_id' => $lead->id,
                'project_id' => $property?->project_id ?? $lead->project_id,
                'property_id' => $property?->id,
                'created_by' => $actor?->id,
                'status' => 'pending',
                'amount_minor' => $data['amount_minor'] ?? null,
                'reserved_at' => now(),
                'expires_at' => $data['expires_at'] ?? now()->addDays($holdDays),
                'notes' => $data['notes'] ?? null,
            ]);

            $property?->forceFill(['status' => 'reserved'])->save();

            $this->activities->log($lead, ActivityType::ReservationCreated, $actor, null, ['reservation_id' => $reservation->uuid, 'property_id' => $property?->uuid], $data['decision_reason'] ?? null);
            app(EventRecorder::class)->outcome($lead, EventType::Reservation, ['reservation' => $reservation->uuid], $reservation->uuid);
            ImportantAlerts::aboutLead('reservation_created', $lead, [], true);
            // The signal a campaign can be optimised on, long before the sale.
            app(ConversionRecorder::class)->record($lead, ConversionEvent::Reservation);
            // A trigger for automations and outbound webhooks, after the hold is committed.
            DB::afterCommit(fn () => LeadSignal::dispatch($lead, 'lead.reservation_created', ['reservation' => $reservation->uuid], $actor));

            return $reservation;
        });
    }

    public function confirm(Reservation $reservation, ?User $actor): Reservation
    {
        $this->mustBe($reservation, ['pending']);

        // The deposit has been agreed: the hold no longer lapses on its own.
        $reservation->forceFill(['status' => 'confirmed', 'reserved_at' => now(), 'expires_at' => null])->save();
        LeadSignal::dispatch($reservation->lead, 'lead.reservation_updated', ['reservation' => $reservation->uuid, 'to' => 'confirmed']);
        $this->activities->log($reservation->lead, ActivityType::ReservationUpdated, $actor, null, ['reservation_id' => $reservation->uuid, 'to' => 'confirmed']);

        return $reservation->refresh();
    }

    /**
     * More time on a hold nobody has confirmed yet, a few times at most. Never on one that already ended, never on a
     * confirmed one (it does not lapse), and never past the allowance: a hold is a promise with a clock, not a way to
     * take a unit off the market forever.
     */
    public function extend(Reservation $reservation, ?User $actor, int $days): Reservation
    {
        if ($reservation->status !== 'pending' || $reservation->expires_at === null) {
            throw ValidationException::withMessages(['status' => ['Only a hold that is still running can be extended.']]);
        }

        if ($reservation->extended_count >= self::MAX_EXTENSIONS) {
            throw ValidationException::withMessages(['days' => ['This hold was extended as many times as allowed.']]);
        }

        $days = max(1, min(self::MAX_EXTEND_DAYS, $days));
        $from = $reservation->expires_at->isFuture() ? $reservation->expires_at : now();
        $reservation->forceFill(['expires_at' => $from->copy()->addDays($days), 'extended_count' => $reservation->extended_count + 1])->save();
        $this->activities->log($reservation->lead, ActivityType::ReservationUpdated, $actor, null, ['reservation_id' => $reservation->uuid, 'to' => 'extended', 'days' => $days]);

        return $reservation->refresh();
    }

    /** Let the unit go back on the market now, with the reason a person gave. The same end as a cancelled hold. */
    public function release(Reservation $reservation, ?User $actor, ?string $reason): Reservation
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => ['A reason is required.']]);
        }

        return $this->cancel($reservation, $actor, trim((string) $reason));
    }

    public function cancel(Reservation $reservation, ?User $actor, ?string $reason = null): Reservation
    {
        $this->mustBe($reservation, Reservation::OPEN);
        $this->end($reservation, 'cancelled', $actor, ['cancelled_at' => now(), 'cancel_reason' => $reason]);
        ImportantAlerts::aboutLead('reservation_cancelled', $reservation->lead, [], true);
        LeadSignal::dispatch($reservation->lead, 'lead.reservation_cancelled', ['reservation' => $reservation->uuid]);

        return $reservation->refresh();
    }

    /** The sale: the reservation converts, the unit is sold, the lead is won at the unit's price unless told otherwise. */
    public function convert(Reservation $reservation, User $actor, ?int $dealValueMinor = null): Reservation
    {
        // Revenue starts at a CONFIRMED hold (the deposit agreed). A pending one is a promise with a clock, not a sale:
        // converting it would put the unit's list price into the report as money nobody confirmed.
        $this->mustBe($reservation, ['confirmed']);

        DB::transaction(function () use ($reservation, $actor, $dealValueMinor) {
            $lead = $reservation->lead;
            $property = $reservation->property;
            $value = $dealValueMinor ?? $property?->price_minor ?? $reservation->amount_minor;

            $this->end($reservation, 'converted', $actor, ['converted_at' => now()]);

            if ($property) {
                $property->forceFill(['status' => $property->transaction_type === 'rent' ? 'rented' : 'sold'])->save();
            }

            // Set, not saved: it goes in the same save that makes the lead won, so the sale event
            // carries the figure and a not-yet-won lead is not asked to hold one.
            if ($value) {
                $lead->deal_value_minor = $value;
            }

            $this->outcomes->record($lead, 'won', $actor, null, 'reservation');
        });

        ImportantAlerts::aboutLead('sale_completed', $reservation->lead, [], true);
        LeadSignal::dispatch($reservation->lead, 'lead.sale_completed', ['reservation' => $reservation->uuid]);

        return $reservation->refresh();
    }

    /** Pending holds past their time lapse and release the unit. Returns how many. */
    public function expireDue(): int
    {
        $count = 0;

        Reservation::query()->where('status', 'pending')->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->with(['lead', 'property'])->limit(500)->get()
            ->each(function (Reservation $reservation) use (&$count) {
                $this->end($reservation, 'expired', null, []);
                $count++;
            });

        return $count;
    }

    private function end(Reservation $reservation, string $to, ?User $actor, array $stamp): void
    {
        $reservation->forceFill(['status' => $to] + $stamp)->save();

        $property = $reservation->property;

        // A unit that was held for this reservation goes back on the market — unless it is sold.
        if ($property && $to !== 'converted' && $property->status === 'reserved' && ! Reservation::where('property_id', $property->id)->whereIn('status', Reservation::OPEN)->where('id', '!=', $reservation->id)->exists()) {
            $property->forceFill(['status' => 'available'])->save();
        }

        $this->activities->log($reservation->lead, ActivityType::ReservationUpdated, $actor, $stamp['cancel_reason'] ?? null, ['reservation_id' => $reservation->uuid, 'to' => $to]);
    }

    /** A unit already held for this very lead is theirs to reserve. */
    private function heldFor(Property $property, Lead $lead): bool
    {
        return Reservation::where('property_id', $property->id)->whereIn('status', Reservation::OPEN)->where('lead_id', $lead->id)->exists();
    }

    private function mustBe(Reservation $reservation, array $statuses): void
    {
        if (! in_array($reservation->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => ["A {$reservation->status} reservation cannot do that."]]);
        }
    }
}
