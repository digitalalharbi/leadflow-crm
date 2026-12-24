<?php

namespace App\Domain\RealEstate;

use App\Domain\Leads\OutcomeRecorder;
use App\Domain\Visits\ReservationService;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Models\DealEntry;
use App\Models\DealStep;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Offer → booking → closing, one customer at a time, on top of what already exists.
 *
 * The booking IS a reservation (the unit is held with a clock, so two reps cannot promise the same flat),
 * the closing IS the reservation's conversion (the sale, the unit sold, the customer won), and losing the
 * deal is the ordinary "lost" outcome. This class adds the steps a person sees and the rules between them:
 *
 *  - an offer is rejected or withdrawn only with a reason; a booking is cancelled only with a reason; a deal is lost
 *    only with a lost reason;
 *  - a hold may be extended a few times, never forever;
 *  - a sale is closed only from a CONFIRMED booking and with a figure a person typed — the revenue the report
 *    reads is that figure, written as a confirmed entry, never the unit's list price assumed;
 *  - a customer may skip a step (a booking needs no offer): nothing here forces a path.
 */
class DealClosing
{
    public const MAX_EXTENSIONS = 3;

    public const MAX_EXTEND_DAYS = 14;

    public function __construct(private ActivityLogger $activities, private ReservationService $reservations, private OutcomeRecorder $outcomes) {}

    /** @param array{amount?:?float, valid_days?:?int, note?:?string, property_id?:?string} $data */
    public function offer(Lead $lead, User $actor, ?Property $property, array $data = []): DealStep
    {
        $this->mustBeOpen($lead);

        if (DealStep::where('lead_id', $lead->id)->where('kind', 'offer')->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['kind' => ['There is already an open offer.']]);
        }

        $property ??= $lead->interested_property_id ? Property::find($lead->interested_property_id) : null;

        if ($property && ! $this->offerable($property, $lead)) {
            throw ValidationException::withMessages(['property_id' => ['This unit is not available.']]);
        }

        return DB::transaction(function () use ($lead, $actor, $property, $data) {
            $step = DealStep::create([
                'lead_id' => $lead->id, 'project_id' => $property?->project_id ?? $lead->project_id, 'property_id' => $property?->id,
                'kind' => 'offer', 'status' => 'open', 'created_by' => $actor->id,
                'amount_minor' => isset($data['amount']) ? (int) round($data['amount'] * 100) : null,
                'valid_until' => ! empty($data['valid_days']) ? now()->addDays((int) $data['valid_days']) : null,
                'note' => $data['note'] ?? null,
            ]);

            // Never backwards: an offer lifts a customer to negotiation, and leaves one who is further on alone.
            if ($lead->status->position() < LeadStatus::Negotiation->position()) {
                $lead->update(['status' => LeadStatus::Negotiation]);
            }

            $this->log($lead, $actor, $step, 'offer_made');

            return $step;
        });
    }

    /** accept · reject · withdraw. A refusal or a withdrawal says why. */
    public function decideOffer(DealStep $offer, User $actor, string $decision, ?string $reason): DealStep
    {
        if ($offer->kind !== 'offer' || $offer->status !== 'open') {
            throw ValidationException::withMessages(['status' => ['This offer is already decided.']]);
        }

        if ($decision !== 'accept' && blank($reason)) {
            throw ValidationException::withMessages(['reason' => ['A reason is required.']]);
        }

        $to = ['accept' => 'accepted', 'reject' => 'rejected', 'withdraw' => 'withdrawn'][$decision] ?? null;
        abort_if($to === null, 422);

        $offer->forceFill(['status' => $to, 'reason' => $decision === 'accept' ? null : trim($reason), 'decided_by' => $actor->id, 'decided_at' => now()])->save();
        $this->log($offer->lead, $actor, $offer, 'offer_'.$to);

        return $offer->refresh();
    }

    /** Holds the unit (a reservation with an expiry) and records the booking step. An accepted offer gives the unit and the figure. */
    public function book(Lead $lead, User $actor, ?Property $property, array $data = []): DealStep
    {
        $this->mustBeOpen($lead);

        $offer = DealStep::where('lead_id', $lead->id)->where('kind', 'offer')->where('status', 'accepted')->latest('id')->first();
        $property ??= $offer?->property_id ? Property::find($offer->property_id) : null;
        $amount = isset($data['amount']) ? (int) round($data['amount'] * 100) : $offer?->amount_minor;

        return DB::transaction(function () use ($lead, $actor, $property, $data, $amount) {
            $reservation = $this->reservations->create($lead, $actor, $property, [
                'amount_minor' => $amount,
                'expires_at' => ! empty($data['hold_days']) ? now()->addDays((int) $data['hold_days']) : null,
                'notes' => $data['note'] ?? null,
            ]);

            // Asking twice is still booking once.
            $existing = DealStep::where('reservation_id', $reservation->id)->where('kind', 'booking')->first();

            if ($existing) {
                return $existing;
            }

            $step = DealStep::create([
                'lead_id' => $lead->id, 'project_id' => $reservation->project_id, 'property_id' => $reservation->property_id, 'reservation_id' => $reservation->id,
                'kind' => 'booking', 'status' => 'open', 'created_by' => $actor->id, 'amount_minor' => $reservation->amount_minor, 'valid_until' => $reservation->expires_at,
                'note' => $data['note'] ?? null,
            ]);
            $this->log($lead, $actor, $step, 'booking_held');

            return $step;
        });
    }

    /** Deposit agreed: the hold stops lapsing. */
    public function confirmBooking(DealStep $booking, User $actor): DealStep
    {
        $reservation = $this->openReservation($booking);
        $this->reservations->confirm($reservation, $actor);
        $booking->forceFill(['status' => 'accepted', 'valid_until' => null, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
        $this->log($booking->lead, $actor, $booking, 'booking_confirmed');

        return $booking->refresh();
    }

    /** More time on a hold nobody has confirmed yet, a few times at most. */
    public function extend(DealStep $booking, User $actor, int $days): DealStep
    {
        $reservation = $this->openReservation($booking);

        if ($reservation->status !== 'pending' || $reservation->expires_at === null) {
            throw ValidationException::withMessages(['status' => ['Only a hold that is still running can be extended.']]);
        }

        if ($reservation->extended_count >= self::MAX_EXTENSIONS) {
            throw ValidationException::withMessages(['days' => ['This hold was extended as many times as allowed.']]);
        }

        $days = max(1, min(self::MAX_EXTEND_DAYS, $days));
        $from = $reservation->expires_at->isFuture() ? $reservation->expires_at : now();
        $reservation->forceFill(['expires_at' => $from->copy()->addDays($days), 'extended_count' => $reservation->extended_count + 1])->save();
        $booking->forceFill(['valid_until' => $reservation->expires_at])->save();
        $this->log($booking->lead, $actor, $booking, 'booking_extended', ['days' => $days]);

        return $booking->refresh();
    }

    public function cancelBooking(DealStep $booking, User $actor, ?string $reason): DealStep
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => ['A reason is required.']]);
        }

        $reservation = $this->openReservation($booking);
        $this->reservations->cancel($reservation, $actor, trim($reason));
        $booking->forceFill(['status' => 'cancelled', 'reason' => trim($reason), 'decided_by' => $actor->id, 'decided_at' => now()])->save();
        $this->log($booking->lead, $actor, $booking, 'booking_cancelled');

        return $booking->refresh();
    }

    /** The sale: only from a confirmed booking, at the figure the person typed. The revenue is that figure, entered as confirmed. */
    public function close(DealStep $booking, User $actor, float $dealValue): DealStep
    {
        $reservation = $this->openReservation($booking);

        if ($reservation->status !== 'confirmed') {
            throw ValidationException::withMessages(['status' => ['Confirm the booking before closing the sale.']]);
        }

        if ($dealValue <= 0) {
            throw ValidationException::withMessages(['deal_value' => ['The sale value is required.']]);
        }

        return DB::transaction(function () use ($booking, $reservation, $actor, $dealValue) {
            $minor = (int) round($dealValue * 100);
            $this->reservations->convert($reservation, $actor, $minor);

            $booking->forceFill(['status' => 'done', 'decided_by' => $actor->id, 'decided_at' => now()])->save();

            $closing = DealStep::create([
                'lead_id' => $booking->lead_id, 'project_id' => $booking->project_id, 'property_id' => $booking->property_id, 'reservation_id' => $reservation->id,
                'kind' => 'closing', 'status' => 'done', 'created_by' => $actor->id, 'decided_by' => $actor->id, 'decided_at' => now(), 'amount_minor' => $minor,
            ]);

            $lead = $booking->lead->refresh();
            $this->confirmRevenue($lead, $actor, $minor, 'sale');
            $this->log($lead, $actor, $closing, 'sale_closed');

            return $closing;
        });
    }

    /** The deal is lost: a lost reason is mandatory, the held unit goes back on the market, open offers end. */
    public function lose(Lead $lead, User $actor, string $lostReasonUuid, ?string $note): Lead
    {
        $this->mustBeOpen($lead);
        $reason = LostReason::where('uuid', $lostReasonUuid)->firstOrFail();

        return DB::transaction(function () use ($lead, $actor, $reason, $note) {
            foreach (DealStep::where('lead_id', $lead->id)->where('status', 'open')->get() as $step) {
                if ($step->kind === 'offer') {
                    $step->forceFill(['status' => 'withdrawn', 'reason' => $reason->label, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
                } elseif ($step->kind === 'booking') {
                    $this->cancelBooking($step, $actor, $reason->label);
                }
            }

            // A confirmed booking is still a booking: it is released too, so a lost customer never keeps a unit.
            foreach (DealStep::where('lead_id', $lead->id)->where('kind', 'booking')->where('status', 'accepted')->get() as $step) {
                $this->cancelBooking($step, $actor, $reason->label);
            }

            $lead->forceFill(['lost_note' => $note])->save();
            $this->outcomes->record($lead, 'lost', $actor, $note, 'deal_closing', ['lost_reason_id' => $reason->uuid]);

            return $lead->refresh();
        });
    }

    /** A sale a person confirms after the fact (won by another route). The lead must be won; one figure, typed. */
    public function confirmRevenue(Lead $lead, User $actor, int $amountMinor, string $label = 'sale', ?string $note = null): DealEntry
    {
        if ($lead->status !== LeadStatus::Won) {
            throw ValidationException::withMessages(['lead' => ['Revenue is recorded only for a confirmed sale.']]);
        }

        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => ['The amount is required.']]);
        }

        // One confirmed figure per customer: confirming again corrects it, it does not add a second sale.
        $entry = DealEntry::where('lead_id', $lead->id)->where('kind', 'revenue')->first() ?? new DealEntry(['lead_id' => $lead->id, 'kind' => 'revenue']);
        $entry->fill(['project_id' => $lead->project_id, 'amount_minor' => $amountMinor, 'occurred_on' => now()->toDateString(), 'label' => $label, 'note' => $note, 'confirmed_by' => $actor->id, 'confirmed_at' => now()])->save();
        $lead->forceFill(['deal_value_minor' => $amountMinor])->saveQuietly();

        return $entry;
    }

    private function offerable(Property $property, Lead $lead): bool
    {
        return $property->status === 'available'
            || ($property->status === 'reserved' && Reservation::where('property_id', $property->id)->where('lead_id', $lead->id)->whereIn('status', Reservation::OPEN)->exists());
    }

    private function openReservation(DealStep $booking): Reservation
    {
        if ($booking->kind !== 'booking' || ! in_array($booking->status, ['open', 'accepted'], true) || ! $booking->reservation_id) {
            throw ValidationException::withMessages(['status' => ['This booking is not open.']]);
        }

        $reservation = Reservation::findOrFail($booking->reservation_id);

        if (! in_array($reservation->status, Reservation::OPEN, true)) {
            // The hold ended by itself (it lapsed): the step says so rather than pretending to be open.
            $booking->forceFill(['status' => 'cancelled', 'reason' => $reservation->status === 'expired' ? 'expired' : ($reservation->cancel_reason ?? $reservation->status), 'decided_at' => now()])->save();
            throw ValidationException::withMessages(['status' => ['This booking is not open.']]);
        }

        return $reservation;
    }

    private function mustBeOpen(Lead $lead): void
    {
        if ($lead->status->isClosed()) {
            throw ValidationException::withMessages(['lead' => ['This customer is already closed.']]);
        }
    }

    /** @param array<string,mixed> $extra */
    private function log(Lead $lead, User $actor, DealStep $step, string $event, array $extra = []): void
    {
        $this->activities->log($lead, ActivityType::Updated, $actor, $step->reason, ['deal_step' => $event, 'step' => $step->uuid, 'kind' => $step->kind, 'status' => $step->status, 'amount_minor' => $step->amount_minor] + $extra);
    }
}
