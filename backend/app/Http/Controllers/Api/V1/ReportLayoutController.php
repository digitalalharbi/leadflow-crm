<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Reports\ReportTemplates;
use App\Http\Controllers\Controller;
use App\Models\ReportLayout;
use App\Models\ReportShare;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saved report layouts. Who may make or remove one is who may make a report; the list is the workspace's own
 * (the tenant scope), and a layout carries no numbers, so nothing here can show anybody data.
 */
class ReportLayoutController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index()
    {
        $this->authorize('viewAny', ReportShare::class);

        return ApiResponse::success(['layouts' => ReportLayout::query()->latest('id')->limit(50)->get()->map(fn (ReportLayout $l) => $this->present($l))->values()]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', ReportShare::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'layout' => ['required', 'array', 'min:1', 'max:40'],
            'layout.*.key' => ['required', 'string', 'max:32'],
            'layout.*.on' => ['required', 'boolean'],
            'layout.*.visible_to' => ['sometimes', Rule::in(ReportTemplates::VISIBILITY)],
            'layout.*.days' => ['sometimes', 'nullable', Rule::in(ReportTemplates::PERIODS)],
            'layout.*.options' => ['sometimes', 'nullable', 'array:metrics,platforms'],
            'layout.*.options.metrics' => ['sometimes', 'nullable', 'array', 'max:20'],
            'layout.*.options.metrics.*' => ['string', 'max:32'],
            'layout.*.options.platforms' => ['sometimes', 'nullable', 'array', 'max:12'],
            'layout.*.options.platforms.*' => ['string', 'max:32'],
            'compare' => ['sometimes', 'boolean'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
        ]);

        $layout = ReportLayout::create([
            'name' => $data['name'],
            'layout' => ReportTemplates::normaliseLayout($data['layout'], 'executive'),
            'compare' => (bool) ($data['compare'] ?? false),
            'days' => $data['days'] ?? 30,
            'created_by' => $request->user()->id,
        ]);
        $this->audit->log('report_layout.created', $request->user(), $layout, ['after' => ['name' => $layout->name]]);

        return ApiResponse::created(['layout' => $this->present($layout)]);
    }

    /** Rename a saved layout: the one thing about it that is not already its content. */
    public function update(Request $request, string $uuid)
    {
        $this->authorize('create', ReportShare::class);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $layout = ReportLayout::query()->where('uuid', $uuid)->firstOrFail();
        $before = $layout->name;
        $layout->update(['name' => $data['name']]);
        $this->audit->log('report_layout.renamed', $request->user(), $layout, ['before' => ['name' => $before], 'after' => ['name' => $layout->name]]);

        return ApiResponse::success(['layout' => $this->present($layout)]);
    }

    /** A copy to start from and change, leaving the original alone. */
    public function duplicate(Request $request, string $uuid)
    {
        $this->authorize('create', ReportShare::class);

        $source = ReportLayout::query()->where('uuid', $uuid)->firstOrFail();
        $copy = ReportLayout::create([
            'name' => mb_substr($source->name.' — نسخة', 0, 120),
            'layout' => $source->layout, 'compare' => $source->compare, 'days' => $source->days, 'created_by' => $request->user()->id,
        ]);
        $this->audit->log('report_layout.duplicated', $request->user(), $copy, ['after' => ['name' => $copy->name], 'from' => $source->uuid]);

        return ApiResponse::created(['layout' => $this->present($copy)]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $this->authorize('create', ReportShare::class);

        $layout = ReportLayout::query()->where('uuid', $uuid)->firstOrFail();
        $this->audit->log('report_layout.deleted', $request->user(), $layout, ['before' => ['name' => $layout->name]]);
        $layout->delete();

        return ApiResponse::success(['deleted' => true]);
    }

    /** @return array<string,mixed> */
    private function present(ReportLayout $layout): array
    {
        return ['id' => $layout->uuid, 'name' => $layout->name, 'layout' => $layout->layout, 'compare' => $layout->compare, 'days' => $layout->days, 'created_at' => $layout->created_at?->toIso8601String()];
    }
}
