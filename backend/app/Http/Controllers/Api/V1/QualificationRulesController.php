<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Qualification\QualificationEngine;
use App\Http\Controllers\Controller;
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

        return ApiResponse::success($this->present());
    }

    public function update(Request $request)
    {
        $this->authorize('update', $request->user()->tenant);

        $data = $request->validate([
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
        $before = $this->engine->profileFor();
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

        $profile = QualificationProfile::query()->first() ?? new QualificationProfile;
        $profile->fill([
            'is_enabled' => $data['is_enabled'] ?? $before->is_enabled,
            'min_matches' => $data['min_matches'] ?? $before->min_matches,
            'criteria' => $merged,
            'updated_by' => $request->user()->id,
        ])->save();

        $this->audit->log('qualification.rules_changed', $request->user(), $profile, [
            'enabled' => [$before->is_enabled, $profile->is_enabled],
            'min_matches' => [$before->min_matches, $profile->min_matches],
        ]);

        return ApiResponse::success($this->present());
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

    /** @return array<string,mixed> */
    private function present(): array
    {
        $profile = $this->engine->profileFor();

        return [
            'is_enabled' => (bool) $profile->is_enabled,
            'min_matches' => (int) $profile->min_matches,
            'criteria' => $profile->criteria,
            'reasons' => QualificationEngine::REASONS,
        ];
    }
}
