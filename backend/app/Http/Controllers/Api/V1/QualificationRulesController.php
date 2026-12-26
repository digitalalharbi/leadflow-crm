<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Qualification\QualificationEngine;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Project;
use App\Models\QualificationProfile;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * The workspace's own qualification rules, and the one-time pass that applies them to the leads it already
 * has. Admin only (it decides who is called first), every change on the audit trail, and the pass always
 * shows what it would do before it does it.
 */
class QualificationRulesController extends Controller
{
    public function __construct(private QualificationEngine $engine, private AuditLogger $audit) {}

    public function show(Request $request)
    {
        $this->authorize('view', $request->user()->tenant);

        return ApiResponse::success($this->present($this->project($request->query('project'))));
    }

    /**
     * The same rules, to read: what a rep needs to understand why a customer was judged as they were (which facts count,
     * which are required, how many of the optional ones are enough). Nothing here can change them, and nothing but the
     * rules themselves is returned. Only the people who work on customers inside the company: never an outside window, never finance.
     */
    public function readable(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        // How a customer is judged is internal: the two outside windows and finance do not work on customers.
        $user = $request->user();
        abort_if($user->isExternal() || $user->role === Role::Finance, 403);

        $present = $this->present($this->project($request->query('project')));

        return ApiResponse::success(array_intersect_key($present, array_flip(['project_id', 'inherits_workspace', 'version', 'is_enabled', 'min_matches', 'criteria'])));
    }

    public function update(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate([
            'project' => ['nullable', 'uuid'],
            'is_enabled' => ['sometimes', 'boolean'],
            'min_matches' => ['sometimes', 'integer', 'between:0,7'],
            'criteria' => ['sometimes', 'array'],
            'criteria.*.enabled' => ['sometimes', 'boolean'],
            'criteria.*.mode' => ['sometimes', 'in:required,optional'],
            'criteria.*.params' => ['sometimes', 'array'],
            'criteria.*.params.minutes' => ['sometimes', 'integer', 'between:1,525600'],
            'criteria.*.params.min' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'criteria.*.params.values' => ['sometimes', 'array', 'max:50'],
            'criteria.*.params.values.*' => ['string', 'max:80'],
        ]);

        // Only the criteria this product knows: an unknown key is ignored, never stored.
        $project = $this->project($data['project'] ?? null);
        $own = QualificationProfile::query()->where('project_id', $project?->id)->first();
        // A project without a profile of its own starts from the workspace's, so the first edit changes only what it names.
        $before = $own ?? $this->engine->profileFor();
        $before->criteria = $this->engine->normalise($before->criteria ?? []);
        $merged = $this->engine->normalise(array_replace_recursive(
            $before->criteria,
            array_intersect_key($data['criteria'] ?? [], QualificationEngine::CRITERIA),
        ));

        // A list is replaced, not merged element by element.
        foreach (['city', 'source'] as $key) {
            if (isset($data['criteria'][$key]['params']['values'])) {
                $merged[$key]['params']['values'] = array_values($data['criteria'][$key]['params']['values']);
            }
        }

        $profile = $own ?? new QualificationProfile;
        $behaviour = fn ($criteria, $min) => json_encode([$criteria, (int) $min]);
        $changed = $own === null || $behaviour($before->criteria, $before->min_matches) !== $behaviour($merged, $data['min_matches'] ?? $before->min_matches);

        $profile->fill([
            'project_id' => $project?->id,
            'is_enabled' => $data['is_enabled'] ?? $before->is_enabled,
            'min_matches' => $data['min_matches'] ?? $before->min_matches,
            'criteria' => $merged,
            'updated_by' => $request->user()->id,
            // The version moves only when the way a lead is judged moves, so a verdict can say which rules gave it.
            'version' => $own === null ? 1 : (int) $own->version + ($changed ? 1 : 0),
        ])->save();

        $this->audit->log('qualification.rules_changed', $request->user(), $profile, [
            'enabled' => [$before->is_enabled, $profile->is_enabled],
            'min_matches' => [$before->min_matches, $profile->min_matches],
        ]);

        return ApiResponse::success($this->present($project));
    }

    /** Dry run by default: says what would change, by verdict, and writes nothing. */
    public function run(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate(['dry_run' => ['sometimes', 'boolean'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:20000']]);
        $dry = (bool) ($data['dry_run'] ?? true);

        $result = $this->engine->backfill($dry, $data['limit'] ?? null);

        if (! $dry) {
            $this->audit->log('qualification.backfill', $request->user(), null, ['scanned' => $result['scanned'], 'changed' => $result['changed']]);
        }

        return ApiResponse::success(['dry_run' => $dry] + $result);
    }

    private function project(?string $uuid): ?Project
    {
        return $uuid ? Project::query()->where('uuid', $uuid)->firstOrFail() : null;
    }

    /** @return array<string,mixed> */
    private function present(?Project $project = null): array
    {
        $profile = $this->engine->profileFor(null, $project?->id);

        return [
            'project_id' => $project?->uuid,
            'inherits_workspace' => $project !== null && $profile->project_id === null,
            'version' => (int) $profile->version,
            'is_enabled' => (bool) $profile->is_enabled,
            'min_matches' => (int) $profile->min_matches,
            'criteria' => $profile->criteria,
            'reasons' => QualificationEngine::REASONS,
        ];
    }
}
