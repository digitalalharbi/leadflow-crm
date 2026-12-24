<?php

namespace App\Domain\RealEstate;

use App\Models\Project;

/**
 * What the real-estate template means for one project, read from `projects.sales_template*`.
 *
 * A project without a template is the general CRM and gets none of this: no visit rules, no
 * stage narrowing. The template is switched on and off per project and every knob has a default,
 * so a manager who changes nothing still gets a working floor.
 */
class SalesTemplate
{
    public const REAL_ESTATE = 'real_estate';

    /** The path a real-estate lead may take, in order. Each one can be turned off per project. */
    public const STAGES = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost'];

    /** Stages a project may never switch off: an opportunity is always at its start or its end. */
    public const FIXED = ['new', 'won', 'lost'];

    public const DEFAULTS = [
        'hold_days' => 3,
        'stages' => self::STAGES,
        'visit_rules' => ['rep_overlap' => true, 'unit_overlap' => true, 'capacity_per_slot' => null, 'buffer_minutes' => 0],
        'stall_days' => 7,
        'no_reply_hours' => 24,
    ];

    public static function active(?Project $project): bool
    {
        return $project?->sales_template === self::REAL_ESTATE;
    }

    /** @return array<string,mixed> */
    public static function config(?Project $project): array
    {
        $stored = is_array($project?->sales_template_config) ? $project->sales_template_config : [];

        return self::normalise($stored);
    }

    /** @return array<string,mixed> */
    public static function normalise(array $input): array
    {
        $rules = array_intersect_key((array) ($input['visit_rules'] ?? []), self::DEFAULTS['visit_rules']) + self::DEFAULTS['visit_rules'];
        $stages = array_values(array_unique([...self::FIXED, ...array_intersect((array) ($input['stages'] ?? self::STAGES), self::STAGES)]));
        usort($stages, fn ($a, $b) => array_search($a, self::STAGES, true) <=> array_search($b, self::STAGES, true));

        return [
            'hold_days' => max(1, min(30, (int) ($input['hold_days'] ?? self::DEFAULTS['hold_days']))),
            'stages' => $stages,
            'visit_rules' => [
                'rep_overlap' => (bool) $rules['rep_overlap'],
                'unit_overlap' => (bool) $rules['unit_overlap'],
                'capacity_per_slot' => $rules['capacity_per_slot'] === null || $rules['capacity_per_slot'] === '' ? null : max(1, min(100, (int) $rules['capacity_per_slot'])),
                'buffer_minutes' => max(0, min(240, (int) $rules['buffer_minutes'])),
            ],
            'stall_days' => max(1, min(90, (int) ($input['stall_days'] ?? self::DEFAULTS['stall_days']))),
            'no_reply_hours' => max(1, min(720, (int) ($input['no_reply_hours'] ?? self::DEFAULTS['no_reply_hours']))),
        ];
    }

    /** Is this stage one the project's customers pass through? Closed outcomes always apply. */
    public static function appliesStage(?Project $project, string $stage): bool
    {
        if (! self::active($project)) {
            return true;
        }

        return in_array($stage, self::config($project)['stages'], true) || ! in_array($stage, self::STAGES, true);
    }
}
