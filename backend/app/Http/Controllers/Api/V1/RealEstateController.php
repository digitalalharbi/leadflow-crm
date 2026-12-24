<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\RealEstate\Opportunity;
use App\Domain\RealEstate\SalesTemplate;
use App\Http\Controllers\Controller;
use App\Models\DealEntry;
use App\Models\Lead;
use App\Models\Project;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The real-estate template of a project, and one customer's opportunity read through it. */
class RealEstateController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    /** The customer ↔ project ↔ unit view of one lead: what is known, what is offered, what happened. */
    public function opportunity(string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        $revenue = Permissions::has(request()->user(), 'revenue.view') ? DealEntry::where('lead_id', $lead->id)->where('kind', 'revenue')->first() : null;

        return ApiResponse::success(['opportunity' => Opportunity::for($lead) + [
            // Offer → booking → closing as recorded, and the revenue a person confirmed (only for who may see money).
            'steps' => DealClosingController::steps($lead),
            'confirmed_revenue' => $revenue ? ['amount' => $revenue->amount_minor / 100, 'confirmed_at' => $revenue->confirmed_at?->toIso8601String()] : null,
        ]]);
    }

    public function template(string $uuid)
    {
        $project = Project::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $project);

        return ApiResponse::success(['template' => $this->present($project)]);
    }

    /** Switch the template on or off for a project and tune it. Off leaves every lead and unit as it is. */
    public function update(Request $request, string $uuid)
    {
        $project = Project::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $project);

        $data = $request->validate([
            'template' => ['present', 'nullable', Rule::in([SalesTemplate::REAL_ESTATE])],
            'config' => ['nullable', 'array'],
            'config.hold_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'config.stall_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'config.no_reply_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'config.stages' => ['nullable', 'array'],
            'config.stages.*' => ['string', Rule::in(SalesTemplate::STAGES)],
            'config.visit_rules' => ['nullable', 'array'],
            'config.visit_rules.rep_overlap' => ['nullable', 'boolean'],
            'config.visit_rules.unit_overlap' => ['nullable', 'boolean'],
            'config.visit_rules.capacity_per_slot' => ['nullable', 'integer', 'min:1', 'max:100'],
            'config.visit_rules.buffer_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
        ]);

        $before = ['template' => $project->sales_template, 'config' => $project->sales_template_config];
        $config = array_key_exists('config', $data) && $data['config'] !== null
            ? SalesTemplate::normalise(array_replace_recursive(SalesTemplate::config($project), $data['config']))
            : $project->sales_template_config;

        $project->forceFill(['sales_template' => $data['template'], 'sales_template_config' => $data['template'] === null ? $project->sales_template_config : $config])->save();

        $this->audit->log('project.sales_template_changed', $request->user(), $project, ['before' => $before, 'after' => ['template' => $project->sales_template, 'config' => $project->sales_template_config]]);

        return ApiResponse::success(['template' => $this->present($project->refresh())]);
    }

    /** @return array<string,mixed> */
    private function present(Project $project): array
    {
        return [
            'template' => $project->sales_template,
            'active' => SalesTemplate::active($project),
            'config' => SalesTemplate::config($project),
            'stages' => SalesTemplate::STAGES,
            'fixed_stages' => SalesTemplate::FIXED,
        ];
    }
}
