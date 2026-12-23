<?php

namespace App\Domain\Analytics;

use App\Domain\Leads\InterestEngine;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;

/**
 * The real-estate funnel: Lead → Qualified → Interested → Visit → Reservation → Won.
 *
 * A lead counts at every step up to the furthest one it reached — a won lead was, by definition,
 * qualified, interested, saw the unit and held it — so each step is never larger than the one
 * before it and the drop between two steps is the number that was lost there. One SQL pass, so a
 * workspace with a hundred thousand leads costs the same as one with a hundred.
 *
 * A *visit* is one that happened (completed); booked ones are reported beside it, not instead.
 */
class LeadFunnel
{
    public const STEPS = ['leads', 'qualified', 'interested', 'visit', 'reservation', 'won'];

    /** The whole road a report walks, from the same conditions plus the steps only it shows. */
    public const FULL_STEPS = ['leads', 'contacted', 'replied', 'qualified', 'interested', 'appointment', 'visit', 'reservation', 'negotiation', 'won'];

    /** @param  Builder<Lead>  $leads  Already scoped. @return array<string,int> */
    public static function full(Builder $leads): array
    {
        ['steps' => $steps, 'booked' => $booked] = self::counts($leads);
        $reservation = self::stages()['reservation'];

        // Reached it or anything past it, the same rule as every other step.
        $row = (clone $leads)->reorder()->selectRaw("
            count(*) filter (where leads.first_contact_at is not null or leads.first_response_at is not null or leads.status not in ('new')) as contacted,
            count(*) filter (where leads.first_response_at is not null or leads.status in ('replied','qualified','appointment','negotiation','won')) as replied,
            count(*) filter (where leads.status in ('negotiation','won') or {$reservation}) as negotiation
        ")->first();

        return $steps + ['contacted' => (int) $row->contacted, 'replied' => (int) $row->replied, 'appointment' => $booked, 'negotiation' => (int) $row->negotiation];
    }

    /**
     * Each step as a SQL condition on `leads`: "reached this one, or any later one". The same
     * five conditions serve the funnel, the campaign table and the trend, so a number cannot
     * mean one thing on one screen and another on the next.
     *
     * @return array{qualified:string, interested:string, visit:string, reservation:string, won:string, booked:string}
     */
    public static function stages(): array
    {
        $levels = "'".implode("','", InterestEngine::INTERESTED)."'";

        $won = "leads.status = 'won'";
        $reservation = "(exists (select 1 from reservations r where r.lead_id = leads.id and r.status in ('pending','confirmed','converted')) or {$won})";
        $visit = "(exists (select 1 from appointments av where av.lead_id = leads.id and av.deleted_at is null and av.status = 'completed') or {$reservation})";
        // Somebody who booked or sat in an appointment is interested, whatever the interest engine last said: a step is
        // "reached it or anything past it", so the funnel cannot widen after Interested.
        $booked = self::booked($visit);
        $interested = "(leads.interest_level in ({$levels}) or {$booked})";
        $qualified = "(leads.qualification_status = 'qualified' or leads.status in ('qualified','appointment','negotiation','won') or {$interested})";

        return compact('qualified', 'interested', 'visit', 'reservation', 'won', 'booked');
    }

    /**
     * "Reached an appointment, or anything past it": a booked appointment, or a stage the lead was moved
     * to by hand (appointment, negotiation, won), or a visit that happened. A lead a rep walked through the
     * pipeline by stage has no appointment row, and a report that counted only rows showed a won lead
     * that never had an appointment, so its funnel widened after "appointment".
     */
    public static function booked(string $visit): string
    {
        return "(exists (select 1 from appointments ab where ab.lead_id = leads.id and ab.deleted_at is null and ab.status in ('confirmed','rescheduled','scheduled','completed')) or leads.status in ('appointment','negotiation','won') or {$visit})";
    }

    /**
     * @param  Builder<Lead>  $leads  Already scoped (period, project, campaign, who may see it).
     * @return array{steps:array<string,int>, booked:int}
     */
    public static function counts(Builder $leads): array
    {
        $stage = self::stages();
        ['won' => $won, 'reservation' => $reservation, 'visit' => $visit, 'interested' => $interested, 'qualified' => $qualified, 'booked' => $booked] = $stage;

        $row = (clone $leads)->reorder()->selectRaw("
            count(*) as leads,
            count(*) filter (where {$qualified}) as qualified,
            count(*) filter (where {$interested}) as interested,
            count(*) filter (where {$visit}) as visit,
            count(*) filter (where {$reservation}) as reservation,
            count(*) filter (where {$won}) as won,
            count(*) filter (where {$booked}) as booked
        ")->first();

        return [
            'steps' => collect(self::STEPS)->mapWithKeys(fn (string $step) => [$step => (int) $row->{$step}])->all(),
            'booked' => (int) $row->booked,
        ];
    }
}
