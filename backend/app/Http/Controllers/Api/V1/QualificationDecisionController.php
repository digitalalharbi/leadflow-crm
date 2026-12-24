<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\LeadCounters;
use App\Domain\Qualification\QualificationEngine;
use App\Enums\ActivityType;
use App\Enums\QualificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadResource;
use App\Models\Lead;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Leads\ActivityLogger;
use App\Support\ApiResponse;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * A person's qualification decision: qualified, or not qualified with a reason.
 *
 * One tap from the lead, the list (many at once) and the inbox. It writes the lead's timeline and the audit
 * trail, and from then on no rule or answer moves the status: a person's word stands. It never changes the
 * pipeline stage, so "Lost needs a reason" is untouched.
 */
class QualificationDecisionController extends Controller
{
    public function __construct(
        private QualificationEngine $engine,
        private ActivityLogger $activities,
        private AuditLogger $audit,
    ) {}

    public function decide(Request $request, string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);

        $data = $this->validated($request);
        $this->record($lead, $data, $request->user());

        $lead->refresh()->load(['assignee:id,uuid,name', 'project:id,uuid,name', 'lostReason:id,uuid,label']);

        return ApiResponse::success(['lead' => new LeadResource($lead)], 'Saved.');
    }

    public function bulk(Request $request)
    {
        $data = $this->validated($request) + $request->validate([
            'uuids' => ['required', 'array', 'min:1', 'max:200'],
            'uuids.*' => ['uuid'],
        ]);

        // Only the leads this person may see and work: another workspace's, or a colleague's, is "not found".
        $leads = Lead::query()->visibleTo($request->user())->whereIn('uuid', Uuid::onlyValid($data['uuids']))->get();
        $done = 0;

        DB::transaction(function () use ($leads, $data, $request, &$done) {
            foreach ($leads as $lead) {
                if ($request->user()->can('update', $lead)) {
                    $this->record($lead, $data, $request->user());
                    $done++;
                }
            }
        });

        return ApiResponse::success(['updated' => $done, 'skipped' => count($data['uuids']) - $done]);
    }

    /** The counts behind the qualification board: the shared LeadCounters rules, over what this person sees. */
    public function board(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $user = $request->user();
        $keys = ['qualified', 'not_qualified', 'needs_review', 'unreachable', 'unassessed', 'open'];
        $counts = LeadCounters::tally(Lead::query()->visibleTo($user), $keys, LeadCounters::timezoneFor($user), LeadCounters::targetFor($user));

        $open = fn () => Lead::query()->visibleTo($user)->whereRaw(LeadCounters::rule('open'));

        $bySource = $open()->selectRaw("coalesce(leads.qualification_source, 'none') as who, count(*) as n")->groupByRaw("coalesce(leads.qualification_source, 'none')")->pluck('n', 'who');
        $reasons = $open()->where('qualification_status', QualificationStatus::NotQualified->value)
            ->selectRaw("coalesce(leads.qualification_reason, 'other') as why, count(*) as n")->groupByRaw("coalesce(leads.qualification_reason, 'other')")->orderByDesc('n')->limit(8)->pluck('n', 'why');

        $profile = $this->engine->profileFor();

        return ApiResponse::success([
            'counts' => collect($keys)->mapWithKeys(fn ($k) => [$k => $counts[$k]])->all(),
            'by_source' => [
                'rule' => (int) ($bySource['rule'] ?? 0),
                'manual' => (int) ($bySource['manual'] ?? 0),
                'none' => (int) ($bySource['none'] ?? 0) + (int) ($bySource['answers'] ?? 0),
            ],
            'reasons' => $reasons->map(fn ($n, $r) => ['reason' => $r, 'count' => (int) $n])->values()->all(),
            'rules_on' => (bool) $profile->is_enabled,
        ]);
    }

    /** @return array{decision: string, reason: ?string, note: ?string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'decision' => ['required', Rule::in([QualificationStatus::Qualified->value, QualificationStatus::NotQualified->value])],
            // Not qualified always says why: a pipeline that can discard silently cannot report why.
            'reason' => ['required_if:decision,not_qualified', 'nullable', Rule::in(QualificationEngine::REASONS)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function record(Lead $lead, array $data, User $actor): void
    {
        $decision = QualificationStatus::from($data['decision']);
        $this->engine->decide($lead, $decision, $actor, $data['reason'] ?? null, $data['note'] ?? null);

        $this->activities->log($lead, ActivityType::QualificationUpdated, $actor, null, [
            'decision' => $decision->value,
            'source' => QualificationEngine::SOURCE_MANUAL,
            'reason' => $data['reason'] ?? null,
        ]);

        $this->audit->log('lead.qualification_decided', $actor, $lead, [
            'decision' => $decision->value,
            'reason' => $data['reason'] ?? null,
        ]);
    }
}
