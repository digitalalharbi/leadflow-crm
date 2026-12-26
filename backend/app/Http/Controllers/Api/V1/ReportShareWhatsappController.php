<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Automation\ActionLog;
use App\Domain\Automation\ActionWords;
use App\Http\Controllers\Controller;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\ReportShare;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * Suggests sending a report link to a customer on WhatsApp. It only writes a proposal that waits in the automation
 * history; nothing is sent until a person allowed to decide approves it there (`automation/history/{id}/approve`),
 * which runs the same guardrails as every other message. The proposal carries the link and the company name, no
 * personal data about the customer.
 */
class ReportShareWhatsappController extends Controller
{
    public function __construct(private AuditLogger $audit, private ActionLog $log) {}

    /** What happened to the proposals for one link: waiting, set aside, sent or failed. */
    public function index(Request $request, string $uuid)
    {
        $share = ReportShare::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $share);

        $rows = AutomationActionLog::query()->where('action_type', 'share_report')->where('action->share_uuid', $share->uuid)
            ->whereHas('lead', fn ($lead) => $lead->visibleTo($request->user()))->with('lead:id,uuid,full_name')
            ->latest('id')->limit(20)->get();

        return ApiResponse::success(['proposals' => $rows->map(fn (AutomationActionLog $row) => [
            'id' => $row->uuid,
            'lead' => ['id' => $row->lead?->uuid, 'name' => $row->lead?->full_name],
            'state' => match ($row->result) {
                AutomationActionLog::NEEDS_HUMAN => 'awaiting',
                AutomationActionLog::SKIPPED => 'rejected',
                AutomationActionLog::FAILED => 'failed',
                default => 'sent',
            },
            'at' => ($row->decided_at ?? $row->happened_at)?->toIso8601String(),
        ])->values()->all()]);
    }

    public function propose(Request $request, string $uuid)
    {
        $share = ReportShare::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $share);
        abort_if($share->status() !== 'active', 422, 'Only an active link can be shared.');

        $data = $request->validate(['lead' => ['required', 'uuid']]);
        $lead = Lead::query()->visibleTo($request->user())->where('uuid', $data['lead'])->firstOrFail();

        $existing = AutomationActionLog::query()->where('lead_id', $lead->id)->where('action_type', 'share_report')
            ->where('result', AutomationActionLog::NEEDS_HUMAN)->whereNull('decided_at')
            ->where('action->share_uuid', $share->uuid)->first();

        if ($existing !== null) {
            return ApiResponse::success(['proposal' => ['id' => $existing->uuid, 'result' => $existing->result, 'created' => false]]);
        }

        $action = ['type' => 'share_report', 'share_uuid' => $share->uuid, 'rule_name' => 'مشاركة تقرير'];
        $entry = $this->log->record($lead, null, 'report.share', $action, AutomationActionLog::NEEDS_HUMAN, [
            'description' => 'اقتراح: '.ActionWords::for($action).' «'.$share->name.'» — ينتظر موافقتك.',
        ], AutomationRule::MODE_RECOMMEND);

        abort_if($entry === null, 500, 'The proposal could not be saved.');
        $this->audit->log('report_share.whatsapp_proposed', $request->user(), $share, ['lead' => $lead->uuid]);

        return ApiResponse::created(['proposal' => ['id' => $entry->uuid, 'result' => $entry->result, 'created' => true]]);
    }
}
