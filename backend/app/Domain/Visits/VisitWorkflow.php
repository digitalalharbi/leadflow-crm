<?php

namespace App\Domain\Visits;

use App\Domain\Leads\OutcomeRecorder;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\RealEstate\VisitConflict;
use App\Domain\RealEstate\VisitConflicts;
use App\Domain\Tracking\EventRecorder;
use App\Domain\Tracking\EventType;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Models\Appointment;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ImportantNotification;
use App\Services\Leads\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The life of a visit: asked for → confirmed → (moved) → done or missed → what came of it.
 *
 * Every step is one method that checks the move is allowed, stamps the moment, writes the
 * lead's story and does what must follow — the stage, the follow-up for someone who did not
 * come, the reservation for someone who wants to hold a unit. A visit that happened and has no
 * outcome is the thing this exists to prevent: it is either a sale nobody recorded or a customer
 * nobody called back.
 *
 *   requested   →  confirmed · cancelled
 *   confirmed   →  rescheduled · completed · no_show · cancelled
 *   rescheduled →  rescheduled · completed · no_show · cancelled
 *   no_show     →  rescheduled · cancelled
 *   completed · cancelled   end
 */
class VisitWorkflow
{
    private const MOVES = [
        Appointment::REQUESTED => [Appointment::CONFIRMED, Appointment::CANCELLED],
        Appointment::CONFIRMED => [Appointment::RESCHEDULED, Appointment::COMPLETED, Appointment::NO_SHOW, Appointment::CANCELLED],
        Appointment::RESCHEDULED => [Appointment::RESCHEDULED, Appointment::COMPLETED, Appointment::NO_SHOW, Appointment::CANCELLED],
        Appointment::NO_SHOW => [Appointment::RESCHEDULED, Appointment::CANCELLED],
        Appointment::COMPLETED => [],
        Appointment::CANCELLED => [],
    ];

    /** What a rep's word about a finished visit does to the lead — the same presses as the work queue. */
    private const OUTCOME_TO_RESULT = ['interested' => 'interested', 'follow_up' => 'call_later', 'reservation' => 'reservation', 'lost' => 'lost'];

    public function __construct(private ActivityLogger $activities, private OutcomeRecorder $outcomes) {}

    /** The moves open to a visit now, for the screen to offer only those. */
    public static function movesFrom(string $status): array
    {
        return self::MOVES[$status === 'scheduled' ? Appointment::CONFIRMED : $status] ?? [];
    }

    /**
     * The customer asked to come and see it. One open request per lead: asking twice is still
     * asking once, and a second row would give the sales floor two things to confirm.
     */
    public function request(Lead $lead, ?User $actor = null, string $source = 'customer', array $attributes = []): Appointment
    {
        $why = $this->takeDecisionReason($attributes);

        $open = Appointment::where('lead_id', $lead->id)->whereIn('status', Appointment::LIVE)->latest('id')->first();

        if ($open) {
            return $open;
        }

        $visit = Appointment::create($attributes + [
            'lead_id' => $lead->id,
            'project_id' => $lead->project_id,
            'property_id' => $lead->interested_property_id,
            'assigned_to' => $lead->assigned_to,
            'created_by' => $actor?->id,
            'scheduled_at' => null,
            'status' => Appointment::REQUESTED,
            'source' => $source,
        ]);
        $visit->forceFill(['requested_at' => now()])->save();

        $this->activities->log($lead, ActivityType::VisitUpdated, $actor, null, ['appointment_id' => $visit->uuid, 'to' => Appointment::REQUESTED, 'source' => $source], $why);
        app(EventRecorder::class)->outcome($lead, EventType::AppointmentRequest, ['appointment' => $visit->uuid], $visit->uuid);

        return $visit;
    }

    /** The optional reason a person gave for the decision; it belongs on the journey entry, never on the visit row. */
    private function takeDecisionReason(array &$attributes): ?string
    {
        $why = $attributes['decision_reason'] ?? null;
        unset($attributes['decision_reason']);

        return filled($why) ? (string) $why : null;
    }

    /** A rep books a visit. If the customer had already asked for one, that request is the one that gets its time. */
    public function book(Lead $lead, User $actor, \DateTimeInterface $at, array $attributes = []): Appointment
    {
        return DB::transaction(fn () => $this->bookInside($lead, $actor, $at, $attributes));
    }

    private function bookInside(Lead $lead, User $actor, \DateTimeInterface $at, array $attributes): Appointment
    {
        $override = ['override_conflicts' => ! empty($attributes['override_conflicts'])];
        unset($attributes['override_conflicts']);
        $why = $this->takeDecisionReason($attributes);

        $requested = Appointment::where('lead_id', $lead->id)->where('status', Appointment::REQUESTED)->latest('id')->first();

        if ($requested) {
            return $this->transition($requested, Appointment::CONFIRMED, $actor, ['scheduled_at' => $at, 'decision_reason' => $why] + $override + $attributes);
        }

        $this->guard($lead, $lead->project_id ? Project::find($lead->project_id) : null, $lead->assigned_to ?? $actor->id, $attributes['property_id'] ?? $lead->interested_property_id,
            $at, (int) ($attributes['duration_minutes'] ?? 60), null, $actor, $override);

        $visit = Appointment::create($attributes + [
            'lead_id' => $lead->id,
            'project_id' => $lead->project_id,
            'property_id' => $lead->interested_property_id,
            'assigned_to' => $lead->assigned_to ?? $actor->id,
            'created_by' => $actor->id,
            'scheduled_at' => $at,
            'status' => Appointment::CONFIRMED,
            'source' => 'rep',
        ]);
        $visit->forceFill(['confirmed_at' => now()])->save();

        $this->activities->log($lead, ActivityType::AppointmentCreated, $actor,
            'موعد في '.$visit->scheduled_at->toDayDateTimeString(), ['appointment_id' => $visit->uuid], $why);
        app(EventRecorder::class)->outcome($lead, EventType::AppointmentRequest, ['appointment' => $visit->uuid, 'at' => $visit->scheduled_at->toIso8601String()], $visit->uuid);
        $this->advanceStage($lead, $actor, $visit->uuid);

        return $visit;
    }

    /**
     * @param  array{scheduled_at?:mixed, reason?:?string, location?:?string}  $data
     */
    public function transition(Appointment $visit, string $to, ?User $actor, array $data = []): Appointment
    {
        return DB::transaction(fn () => $this->transitionInside($visit, $to, $actor, $data));
    }

    private function transitionInside(Appointment $visit, string $to, ?User $actor, array $data): Appointment
    {
        $from = $visit->status === 'scheduled' ? Appointment::CONFIRMED : $visit->status;

        if (! in_array($to, self::MOVES[$from] ?? [], true)) {
            throw ValidationException::withMessages(['status' => ["A {$from} visit cannot become {$to}."]]);
        }

        // Confirming or moving a visit needs a time; nothing else does.
        if (in_array($to, [Appointment::CONFIRMED, Appointment::RESCHEDULED], true) && empty($data['scheduled_at'])) {
            throw ValidationException::withMessages(['scheduled_at' => ['A time is needed.']]);
        }

        if (in_array($to, [Appointment::CONFIRMED, Appointment::RESCHEDULED], true)) {
            $this->guard($visit->lead, $visit->project_id ? Project::find($visit->project_id) : null, $visit->assigned_to, $visit->property_id,
                Carbon::parse($data['scheduled_at']), (int) ($visit->duration_minutes ?: 60), $visit->id, $actor, $data);
        }

        $stamp = ['status' => $to];

        match ($to) {
            Appointment::CONFIRMED => $stamp += ['scheduled_at' => $data['scheduled_at'], 'confirmed_at' => now()],
            Appointment::RESCHEDULED => $stamp += ['scheduled_at' => $data['scheduled_at'], 'rescheduled_count' => $visit->rescheduled_count + 1, 'reminded_at' => null],
            Appointment::COMPLETED => $stamp += ['completed_at' => now()],
            Appointment::NO_SHOW => $stamp += ['no_show_at' => now()],
            Appointment::CANCELLED => $stamp += ['cancelled_at' => now()],
        };

        if (! empty($data['location'])) {
            $stamp['location'] = $data['location'];
        }

        if (! empty($data['reason'])) {
            $stamp['outcome_note'] = $data['reason'];
        }

        $visit->forceFill($stamp)->save();
        $lead = $visit->lead;

        $this->activities->log($lead, ActivityType::VisitUpdated, $actor, $data['reason'] ?? null, [
            'appointment_id' => $visit->uuid, 'from' => $from, 'to' => $to, 'at' => $visit->scheduled_at?->toIso8601String(),
        ], $data['decision_reason'] ?? null);

        match ($to) {
            Appointment::CONFIRMED => $this->confirmed($visit, $lead, $actor),
            Appointment::COMPLETED => app(EventRecorder::class)->outcome($lead, EventType::SiteVisit, ['appointment' => $visit->uuid], $visit->uuid),
            Appointment::NO_SHOW => $this->missed($visit, $lead, $actor),
            default => null,
        };

        $this->announce($visit, $lead, $to);

        return $visit->refresh();
    }

    /**
     * What came of a visit. A visit nobody marked done is done by being given a result: saying
     * "interested" about a Tuesday viewing is saying it happened.
     */
    public function outcome(Appointment $visit, string $outcome, User $actor, ?string $note = null, ?string $lostReasonId = null): Appointment
    {
        if (! in_array($outcome, Appointment::OUTCOMES, true)) {
            throw ValidationException::withMessages(['outcome' => ['Unknown outcome.']]);
        }

        if (in_array($visit->status, [Appointment::CANCELLED, Appointment::REQUESTED], true)) {
            throw ValidationException::withMessages(['status' => ['This visit did not happen.']]);
        }

        if (! in_array($visit->status, [Appointment::COMPLETED, Appointment::NO_SHOW], true)) {
            $visit = $this->transition($visit, Appointment::COMPLETED, $actor);
        }

        if ($visit->outcome !== null) {
            return $visit;
        }

        $visit->forceFill(['outcome' => $outcome, 'outcome_at' => now(), 'outcome_note' => $note ?? $visit->outcome_note])->save();
        $lead = $visit->lead;

        // The unit they saw is the unit they are asking about.
        if ($visit->property_id && $lead->interested_property_id !== $visit->property_id) {
            $lead->forceFill(['interested_property_id' => $visit->property_id])->saveQuietly();
        }

        $this->outcomes->record($lead, self::OUTCOME_TO_RESULT[$outcome], $actor, $note, 'visit', array_filter(['lost_reason_id' => $lostReasonId]));

        return $visit->refresh();
    }

    /**
     * Hand a visit to another person. A booked visit with a time is checked against the new person's own
     * diary first, exactly like a booking; a request with no time has nothing to collide with.
     */
    public function assign(Appointment $visit, User $to, ?User $actor, array $data = []): Appointment
    {
        return DB::transaction(fn () => $this->assignInside($visit, $to, $actor, $data));
    }

    private function assignInside(Appointment $visit, User $to, ?User $actor, array $data): Appointment
    {
        $visit->loadMissing('lead');

        if ($visit->scheduled_at !== null && in_array($visit->status, Appointment::BOOKED, true)) {
            $this->guard($visit->lead, $visit->project_id ? Project::find($visit->project_id) : null, $to->id, $visit->property_id,
                $visit->scheduled_at, (int) ($visit->duration_minutes ?: 60), $visit->id, $actor, $data);
        }

        $from = $visit->assigned_to;
        $visit->forceFill(['assigned_to' => $to->id])->save();
        $this->activities->log($visit->lead, ActivityType::VisitUpdated, $actor, null, ['appointment_id' => $visit->uuid, 'assigned_from' => $from, 'assigned_to' => $to->id]);

        return $visit;
    }

    /**
     * Refuse a booking that collides, unless a person who sees the whole floor says to go ahead.
     * Only `override_conflicts` from such a person passes, and the activity records that it did.
     */
    /**
     * Take the booking locks for this unit and this person, held until the surrounding transaction ends. Two
     * bookings for the same unit now queue here, so the second one reads the first one's row when it checks for a
     * collision. The collision rules stay configurable per project (overlap, buffer, capacity), which is why this is a
     * lock and not a unique index: an index could not express them, and would forbid a manager's recorded override.
     * Unit first, then person, always in that order, so two bookings can never wait on each other.
     */
    public static function lockFor(?int $property, ?int $assignee): void
    {
        if ($property) {
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_UNIT, $property]);
        }

        if ($assignee) {
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_REP, $assignee]);
        }
    }

    public const LOCK_UNIT = 7421;

    public const LOCK_REP = 7422;

    private function guard(Lead $lead, ?Project $project, ?int $assignee, ?int $property, \DateTimeInterface $at, int $minutes, ?int $ignoreId, ?User $actor, array $data): void
    {
        self::lockFor($property, $assignee);

        $conflicts = app(VisitConflicts::class)->find($project, $assignee, $property, Carbon::instance($at), $minutes, $ignoreId);

        if ($conflicts === []) {
            return;
        }

        if (! empty($data['override_conflicts']) && $actor?->seesAllLeads()) {
            // Allowed, and on the record: who went past which kind of collision.
            $this->activities->log($lead, ActivityType::VisitUpdated, $actor, null, ['conflict_override' => array_values(array_unique(array_column($conflicts, 'kind')))]);

            return;
        }

        throw VisitConflict::because($conflicts);
    }

    private function confirmed(Appointment $visit, Lead $lead, ?User $actor): void
    {
        $this->advanceStage($lead, $actor, $visit->uuid);
    }

    /** They did not come: somebody calls them in four hours, and the owner is told. */
    private function missed(Appointment $visit, Lead $lead, ?User $actor): void
    {
        $owner = $lead->assigned_to ? User::find($lead->assigned_to) : null;

        if (! FollowUp::where('lead_id', $lead->id)->where('status', FollowUp::PENDING)->exists()) {
            FollowUp::create([
                'lead_id' => $lead->id,
                'assigned_to' => $lead->assigned_to ?? $actor?->id,
                'created_by' => $actor?->id,
                'due_at' => now()->addHours(4),
                'note' => 'لم يحضر الزيارة',
                'status' => FollowUp::PENDING,
            ]);
        }

        $owner?->notify(new ImportantNotification(
            'visit_no_show', 'عميل لم يحضر الزيارة', "{$lead->full_name} لم يحضر موعده — تواصل معه لإعادة الجدولة.", $lead->uuid, null, 'warning',
        ));
    }

    /** What a change means to the people around it, and to any rule listening. */
    private function announce(Appointment $visit, Lead $lead, string $to): void
    {
        $zone = (string) ($lead->tenant?->settings?->timezone ?: 'Asia/Riyadh');
        $at = $visit->scheduled_at?->setTimezone($zone);

        match ($to) {
            Appointment::RESCHEDULED => ImportantAlerts::aboutLead('appointment_changed', $lead, ['appointment_date' => $at?->format('Y-m-d'), 'appointment_time' => $at?->format('H:i')]),
            Appointment::CANCELLED => ImportantAlerts::aboutLead('appointment_cancelled', $lead),
            Appointment::COMPLETED => ImportantAlerts::aboutLead('visit_completed', $lead),
            default => null,
        };

        $signal = match ($to) {
            Appointment::COMPLETED => 'lead.visit_completed',
            Appointment::NO_SHOW => 'lead.no_show',
            Appointment::CONFIRMED, Appointment::RESCHEDULED, Appointment::CANCELLED => 'lead.appointment_updated',
            default => null,
        };

        if ($signal !== null) {
            LeadSignal::dispatch($lead, $signal, ['appointment' => $visit->uuid, 'to' => $to]);
        }
    }

    /** A booked visit is progress, so the stage follows — forwards only. */
    private function advanceStage(Lead $lead, ?User $actor, ?string $appointment = null): void
    {
        LeadSignal::dispatch($lead, 'lead.appointment_created', array_filter(['appointment' => $appointment]), $actor);

        $from = $lead->status;

        if ($from->position() >= LeadStatus::Appointment->position()) {
            return;
        }

        $lead->forceFill(['status' => LeadStatus::Appointment])->save();

        $this->activities->log($lead, ActivityType::StatusChanged, $actor,
            "من {$from->value} إلى appointment", ['from' => $from->value, 'to' => 'appointment']);

        LeadStageChanged::dispatch($lead, $from, LeadStatus::Appointment, $actor, ['by' => 'appointment_booked']);
    }
}
