<?php

namespace App\Domain\RealEstate;

use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Property;

/**
 * How ready a real-estate opportunity looks, from what the customer or the rep DECLARED, by rules a
 * manager can read here and nowhere else.
 *
 * It never reads who the person is: none of their own traits, only the answers about the purchase,
 * and it makes no credit or financing decision — "financing in progress" is what they said, not a
 * verdict on them. With nothing declared the answer is "unrated", never "low".
 */
class RealEstatePriority
{
    public const BASIS = 'declared_rules_v1';

    /** key => points. Every point comes from one of these and nowhere else. */
    public const RULES = [
        'timeline_within_month' => 3, 'timeline_within_3_months' => 2, 'timeline_within_6_months' => 1,
        'financing_ready' => 2, 'financing_in_progress' => 1, 'pays_cash' => 2,
        'budget_fits_unit' => 2, 'budget_below_unit' => -1,
        'asked_for_visit' => 2, 'visit_done' => 2, 'wants_to_reserve' => 2,
    ];

    /** @return array{level:?string, points:int, basis:string, reasons:array<int,array{key:string,points:int}>} */
    public static function for(Lead $lead, ?Property $unit = null): array
    {
        $hit = [];
        $add = function (string $key) use (&$hit) {
            $hit[] = ['key' => $key, 'points' => self::RULES[$key]];
        };

        match ($lead->purchase_timeline) {
            'within_month' => $add('timeline_within_month'),
            'within_3_months' => $add('timeline_within_3_months'),
            'within_6_months' => $add('timeline_within_6_months'),
            default => null,
        };

        if (in_array($lead->financing_status, ['approved', 'not_required'], true)) {
            $add('financing_ready');
        } elseif ($lead->financing_status === 'in_progress') {
            $add('financing_in_progress');
        }

        if ($lead->payment_method === 'cash') {
            $add('pays_cash');
        }

        $price = $unit?->price_minor;
        $budget = $lead->budget_max !== null ? (float) $lead->budget_max : null;

        if ($price !== null && $budget !== null && $budget > 0) {
            $add($budget * 100 >= $price ? 'budget_fits_unit' : 'budget_below_unit');
        }

        if ($lead->appointment_interest) {
            $add('asked_for_visit');
        }

        if (Appointment::where('lead_id', $lead->id)->where('status', Appointment::COMPLETED)->exists()) {
            $add('visit_done');
        }

        if ($lead->reservation_intent) {
            $add('wants_to_reserve');
        }

        $points = array_sum(array_column($hit, 'points'));

        return [
            'level' => $hit === [] ? null : ($points >= 6 ? 'high' : ($points >= 3 ? 'medium' : 'low')),
            'points' => $points,
            'basis' => self::BASIS,
            'reasons' => $hit,
        ];
    }
}
