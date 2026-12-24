<?php

namespace App\Domain\RealEstate;

use App\Models\Appointment;
use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Would this visit collide with another? Three ways it can, each switched by the project's template:
 *
 *   rep       the same person is already somewhere else in that window;
 *   unit      the same unit is already being shown in that window — where the system holds the
 *             inventory, one unit is not shown to two parties at once;
 *   capacity  the project already has as many visits in that window as it can host.
 *
 * Only booked visits count (confirmed or moved). A request has no time, a cancelled or finished
 * visit no longer occupies anything. A project without the template is never checked.
 */
class VisitConflicts
{
    /**
     * @return array<int, array{kind:string, appointment_id:?string, at:?string}>
     */
    public function find(?Project $project, ?int $assigneeId, ?int $propertyId, CarbonInterface $start, int $minutes, ?int $ignoreId = null): array
    {
        if (! SalesTemplate::active($project)) {
            return [];
        }

        $rules = SalesTemplate::config($project)['visit_rules'];
        $buffer = (int) $rules['buffer_minutes'];
        $from = $start->copy()->subMinutes($buffer);
        $to = $start->copy()->addMinutes($minutes + $buffer);

        $overlapping = fn () => Appointment::query()
            ->whereIn('status', Appointment::BOOKED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<', $to)
            ->whereRaw("scheduled_at + (coalesce(duration_minutes, 60) * interval '1 minute') > ?", [$from])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId));

        $found = [];
        $push = function (string $kind, $rows) use (&$found) {
            foreach ($rows as $row) {
                $found[] = ['kind' => $kind, 'appointment_id' => $row->uuid, 'at' => $row->scheduled_at?->toIso8601String()];
            }
        };

        if ($rules['rep_overlap'] && $assigneeId) {
            $push('rep', $overlapping()->where('assigned_to', $assigneeId)->get(['uuid', 'scheduled_at']));
        }

        if ($rules['unit_overlap'] && $propertyId) {
            $push('unit', $overlapping()->where('property_id', $propertyId)->get(['uuid', 'scheduled_at']));
        }

        if ($rules['capacity_per_slot'] !== null && $project) {
            $inProject = $overlapping()->where('project_id', $project->id);
            $count = (clone $inProject)->count();

            if ($count >= (int) $rules['capacity_per_slot']) {
                $push('capacity', $inProject->limit(5)->get(['uuid', 'scheduled_at']));
            }
        }

        return $found;
    }

    /** Reps' bookings for a day range, so the calendar can draw collisions without asking per visit. */
    public static function dayLoad(CarbonInterface $from, CarbonInterface $to): array
    {
        return Appointment::query()->whereIn('status', Appointment::BOOKED)->whereBetween('scheduled_at', [$from, $to])
            ->select('assigned_to', DB::raw('count(*) as visits'))->groupBy('assigned_to')->pluck('visits', 'assigned_to')->all();
    }
}
