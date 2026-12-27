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
        $open = self::openable();

        // Reached it or anything past it, the same rule as every other step.
        $row = (clone $leads)->reorder()->selectRaw("
            count(*) filter (where {$open['contacted']}) as contacted,
            count(*) filter (where {$open['replied']}) as replied,
            count(*) filter (where {$open['negotiation']}) as negotiation
        ")->first();

        return $steps + ['contacted' => (int) $row->contacted, 'replied' => (int) $row->replied, 'appointment' => $booked, 'negotiation' => (int) $row->negotiation];
    }

    /**
     * Every step the funnel can show, as the one condition its card opens with `?funnel=`: the stages plus the steps only the
     * full road has (contacted, replied, appointment, negotiation). `full()` counts with the same text, so a card and its list agree.
     *
     * @return array<string,string>
     */
    public static function openable(): array
    {
        $s = self::stages();

        return $s + [
            'contacted' => "(leads.first_contact_at is not null or leads.first_response_at is not null or leads.status not in ('new'))",
            'replied' => self::replied(),
            'appointment' => $s['booked'],
            'negotiation' => "(leads.status in ('negotiation','won') or {$s['reservation']})",
        ];
    }

    /** Revenue in minor units: the deal value of the won leads, one rule for every report, source row and report link. */
    public static function wonRevenueSelect(string $alias = 'revenue_minor'): string
    {
        return 'coalesce(sum(leads.deal_value_minor) filter (where '.self::stages()['won']."), 0) as {$alias}";
    }

    /** @param  Builder<Lead>  $leads  already scoped. */
    public static function wonRevenue(Builder $leads): int
    {
        return (int) (clone $leads)->reorder()->where('leads.status', 'won')->sum('leads.deal_value_minor');
    }

    /**
     * "Replied" in one sentence, for the funnel and every grouped row: a reply is on record, or the lead is at a stage a
     * reply leads to (it was moved on, and an answer by email never stamps the first-response clock). Like every step it
     * is "reached it or anything past it", so the next step can never be wider than this one. It counts a lead whatever
     * its stage is now; the work queue's `replied` (open, the customer has answered) is a different, current-state rule.
     */
    public static function replied(): string
    {
        return "(leads.first_response_at is not null or leads.status in ('replied','qualified','appointment','negotiation','won'))";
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

        // An opportunity: reached Qualified or anything past it, and not lost. The one definition every cost,
        // forecast and list of opportunities reads; `?funnel=opportunity` opens exactly the people it counts.
        $opportunity = "({$qualified} and leads.status <> 'lost')";

        return compact('qualified', 'interested', 'visit', 'reservation', 'won', 'booked', 'opportunity');
    }

    /**
     * The aggregate columns every grouped report selects, built from the funnel's own conditions, so a platform
     * row, a campaign row, a person's row and the funnel itself cannot count "qualified" or "appointment" in
     * different ways. Each entry is `alias => "count(*) filter (where …)"`; add them with `selectRaw`.
     *
     * `contacted` is "reached, not recorded" (a stamp or a moved stage), `replied` needs an inbound message.
     *
     * @return array<string,string>
     */
    public static function aggregates(): array
    {
        $s = self::stages();

        return [
            'leads' => 'count(*)',
            'contacted' => "count(*) filter (where leads.first_contact_at is not null or leads.first_response_at is not null or leads.status <> 'new')",
            'replied' => 'count(*) filter (where '.self::replied().')',
            'qualified' => "count(*) filter (where {$s['qualified']})",
            'interested' => "count(*) filter (where {$s['interested']})",
            'visits' => "count(*) filter (where {$s['visit']})",
            'reservations' => "count(*) filter (where {$s['reservation']})",
            'appointments' => "count(*) filter (where {$s['booked']})",
            'won' => "count(*) filter (where {$s['won']})",
            'lost' => "count(*) filter (where leads.status = 'lost')",
        ];
    }

    /** `aggregates()` as one select list, optionally only some of them. */
    public static function aggregateSelect(?array $only = null): string
    {
        return collect(self::aggregates())
            ->when($only !== null, fn ($c) => $c->only($only))
            ->map(fn (string $sql, string $alias) => "{$sql} as {$alias}")->implode(', ');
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
