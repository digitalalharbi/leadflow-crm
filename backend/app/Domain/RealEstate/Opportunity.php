<?php

namespace App\Domain\RealEstate;

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Models\Appointment;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Task;
use App\Support\RealEstate;
use App\Support\WorkspaceDay;

/**
 * One customer's opportunity in one project, read from what is already recorded.
 *
 * Nothing here is written and nothing is invented: the value is what a person entered (or "—"), a
 * unit's availability is the unit's own record with who confirmed it, a visit is "done" only when it
 * was marked done, and a reserved unit is never offered as a candidate. The milestones are derived
 * from timestamps the product already keeps, so a customer who skips a step is not forced back to it.
 */
class Opportunity
{
    /** @return array<string,mixed> */
    public static function for(Lead $lead): array
    {
        $project = $lead->project_id ? Project::find($lead->project_id) : null;
        $unit = $lead->interested_property_id ? Property::find($lead->interested_property_id) : null;
        $visits = Appointment::where('lead_id', $lead->id)->orderByDesc('id')->limit(5)->get();
        $reservation = Reservation::where('lead_id', $lead->id)->orderByRaw("case when status in ('pending','confirmed') then 0 else 1 end")->latest('id')->first();

        return [
            'lead' => ['id' => $lead->uuid, 'full_name' => $lead->full_name, 'status' => $lead->status->value],
            'project' => $project ? ['id' => $project->uuid, 'name' => $project->name, 'template' => $project->sales_template] : null,
            'template' => SalesTemplate::active($project),
            'interest' => self::interest($lead),
            'priority' => RealEstatePriority::for($lead, $unit),
            'unit' => $unit ? self::unit($unit, $lead) : null,
            'candidates' => self::candidates($lead, $unit),
            // Three different figures, never summed or substituted for one another.
            'value' => [
                'expected' => $lead->expected_value_minor !== null ? $lead->expected_value_minor / 100 : null,
                'reserved' => $reservation && in_array($reservation->status, Reservation::OPEN, true) && $reservation->amount_minor !== null ? $reservation->amount_minor / 100 : null,
                'realised' => $lead->status === LeadStatus::Won && $lead->deal_value_minor !== null ? $lead->deal_value_minor / 100 : null,
            ],
            'visits' => $visits->map(fn (Appointment $v) => [
                'id' => $v->uuid, 'status' => $v->status === 'scheduled' ? 'confirmed' : $v->status, 'scheduled_at' => $v->scheduled_at?->toIso8601String(),
                'outcome' => $v->outcome, 'happened' => $v->status === Appointment::COMPLETED,
            ])->all(),
            'reservation' => $reservation ? [
                'id' => $reservation->uuid, 'status' => $reservation->status, 'expires_at' => $reservation->expires_at?->toIso8601String(),
                'cancel_reason' => $reservation->cancel_reason,
            ] : null,
            'today_task' => self::todayTask($lead),
            'loss' => $lead->status === LeadStatus::Lost ? ['reason' => $lead->lostReason?->label, 'note' => $lead->lost_note, 'at' => $lead->lost_at?->toIso8601String()] : null,
            'milestones' => self::milestones($lead, $visits, $reservation, $project),
            'next_stage' => self::nextStage($lead, $project),
            'history' => self::history($lead),
        ];
    }

    /** @return array<string,mixed> */
    private static function interest(Lead $lead): array
    {
        return [
            'kind' => $lead->transaction_type,
            'property_type' => $lead->preferred_property_type,
            'unit_type' => $lead->preferred_unit_type,
            'district' => $lead->preferred_district ?? $lead->preferred_location,
            'bedrooms' => $lead->bedrooms,
            'area_sqm' => $lead->area_sqm !== null ? (float) $lead->area_sqm : null,
            'budget_min' => $lead->budget_min !== null ? (float) $lead->budget_min : null,
            'budget_max' => $lead->budget_max !== null ? (float) $lead->budget_max : null,
            'timeline' => $lead->purchase_timeline,
            'financing' => $lead->financing_status,
            'payment_method' => $lead->payment_method,
            'consent_note' => $lead->consent_note,
        ];
    }

    /** @return array<string,mixed> */
    private static function unit(Property $unit, Lead $lead): array
    {
        $mine = Reservation::where('property_id', $unit->id)->where('lead_id', $lead->id)->whereIn('status', Reservation::OPEN)->exists();

        return self::unitRow($unit) + [
            // Offered only when it is free, or already held for this very customer.
            'can_offer' => $unit->status === 'available' || ($unit->status === 'reserved' && $mine),
            'held_for_this_customer' => $mine,
        ];
    }

    /** @return array<string,mixed> */
    private static function unitRow(Property $unit): array
    {
        return [
            'id' => $unit->uuid, 'code' => $unit->code, 'title' => $unit->title, 'status' => $unit->status,
            'price' => $unit->price(), 'unit_type' => $unit->unit_type,
            'availability' => ['source' => $unit->availability_source, 'verified_at' => $unit->availability_verified_at?->toIso8601String(), 'verified' => $unit->availability_verified_at !== null],
        ];
    }

    /**
     * Free units in the same project that fit what was declared. A unit without a price never "fits" a
     * stated budget, and a unit that is reserved, sold, rented or hidden is never a candidate.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function candidates(Lead $lead, ?Property $chosen): array
    {
        if (! $lead->project_id) {
            return [];
        }

        $transaction = match ($lead->transaction_type) {
            'rent' => 'rent', 'buy', 'invest' => 'sale', default => null,
        };
        $type = RealEstate::typeFromWords($lead->preferred_property_type);
        $budget = $lead->budget_max !== null && (float) $lead->budget_max > 0 ? (int) round((float) $lead->budget_max * 100) : null;

        return Property::query()->where('project_id', $lead->project_id)->where('status', 'available')
            ->when($chosen, fn ($q) => $q->where('id', '!=', $chosen->id))
            ->when($transaction, fn ($q) => $q->where('transaction_type', $transaction))
            ->when($type, fn ($q) => $q->where('property_type', $type))
            ->when(filled($lead->preferred_unit_type), fn ($q) => $q->where('unit_type', 'ilike', $lead->preferred_unit_type))
            ->when($lead->bedrooms !== null, fn ($q) => $q->where('bedrooms', $lead->bedrooms))
            ->when($budget !== null, fn ($q) => $q->whereNotNull('price_minor')->where('price_minor', '<=', $budget))
            ->orderBy('price_minor')->limit(5)->get()
            ->map(fn (Property $p) => self::unitRow($p))->all();
    }

    /** The one thing to do today: the earliest open task or follow-up that is due by the end of today. */
    private static function todayTask(Lead $lead): ?array
    {
        $task = Task::where('lead_id', $lead->id)->where('status', 'open')->whereNotNull('due_at')->where('due_at', '<=', WorkspaceDay::end())->orderBy('due_at')->first();
        $follow = FollowUp::where('lead_id', $lead->id)->pending()->where('due_at', '<=', WorkspaceDay::end())->orderBy('due_at')->first();

        $pick = collect([
            $task ? ['kind' => 'task', 'title' => $task->title, 'due_at' => $task->due_at] : null,
            $follow ? ['kind' => 'follow_up', 'title' => $follow->note, 'due_at' => $follow->due_at] : null,
        ])->filter()->sortBy('due_at')->first();

        return $pick ? ['kind' => $pick['kind'], 'title' => $pick['title'], 'due_at' => $pick['due_at']->toIso8601String(), 'overdue' => $pick['due_at']->isPast()] : null;
    }

    /**
     * The path as reached, not as imposed. A step is `at` its recorded moment, or null when it has not
     * happened (or no timestamp is kept for it); a step the project switched off is `applies: false`.
     *
     * @return array<int,array{key:string, at:?string, applies:bool}>
     */
    private static function milestones(Lead $lead, $visits, ?Reservation $reservation, ?Project $project): array
    {
        $visit = fn (array $statuses) => $visits->first(fn (Appointment $v) => in_array($v->status, $statuses, true));
        $done = $visit([Appointment::COMPLETED]);
        $missed = $visit([Appointment::NO_SHOW]);
        $booked = $visits->first(fn (Appointment $v) => $v->confirmed_at !== null);
        $negotiation = LeadActivity::where('lead_id', $lead->id)->where('type', ActivityType::StatusChanged)->where('meta->to', 'negotiation')->oldest()->first();

        $iso = fn ($t) => $t?->toIso8601String();
        $rows = [
            ['inbound', $lead->created_at, 'new'],
            ['first_attempt', $lead->first_contact_at, 'contacted'],
            ['contacted', $lead->first_response_at, 'replied'],
            ['qualified', $lead->qualified_at, 'qualified'],
            ['visit_booked', $booked?->confirmed_at, 'appointment'],
            ['visit_done', $done?->completed_at ?? $missed?->no_show_at, 'appointment'],
            ['negotiation', $negotiation?->created_at, 'negotiation'],
            ['reservation', $reservation?->reserved_at, 'negotiation'],
            ['closed', $lead->won_at ?? $lead->lost_at, 'won'],
        ];

        return array_map(fn (array $r) => [
            'key' => $r[0], 'at' => $iso($r[1]), 'applies' => SalesTemplate::appliesStage($project, $r[2]),
            // A visit step reads "missed" when that is how it ended, so a no-show is never shown as a visit.
            ...($r[0] === 'visit_done' ? ['result' => $done ? 'done' : ($missed ? 'no_show' : null)] : []),
        ], $rows);
    }

    /** The next stage on the project's own path: a stage the project switched off is stepped over. */
    private static function nextStage(Lead $lead, ?Project $project): ?string
    {
        if ($lead->status->isClosed()) {
            return null;
        }

        foreach (SalesTemplate::STAGES as $stage) {
            if (LeadStatus::from($stage)->position() > $lead->status->position() && SalesTemplate::appliesStage($project, $stage) && ! in_array($stage, ['lost'], true)) {
                return $stage;
            }
        }

        return null;
    }

    /** @return array<int,array<string,mixed>> */
    private static function history(Lead $lead): array
    {
        $types = [ActivityType::StatusChanged, ActivityType::AppointmentCreated, ActivityType::VisitUpdated, ActivityType::ReservationCreated, ActivityType::ReservationUpdated, ActivityType::Won, ActivityType::Lost, ActivityType::Assigned];

        return LeadActivity::where('lead_id', $lead->id)->whereIn('type', $types)->with('user:id,name')->latest()->limit(40)->get()
            ->map(fn (LeadActivity $a) => [
                'type' => $a->type->value, 'at' => $a->created_at?->toIso8601String(), 'by' => $a->user?->name,
                'from' => $a->meta['from'] ?? null, 'to' => $a->meta['to'] ?? null, 'note' => $a->description,
            ])->all();
    }
}
