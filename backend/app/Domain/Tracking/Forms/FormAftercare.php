<?php

namespace App\Domain\Tracking\Forms;

use App\Domain\Leads\LeadCounters;
use App\Models\AutomationActionLog as Log;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;

/**
 * What happened to the people a form brought, after they registered: were they given an owner, was someone told, did anyone
 * reach out. One honest state per step per person, counted from facts on the lead and from the Action History, never guessed:
 *
 *   done      it happened (the lead has an owner / was contacted, or the history says completed or recovered)
 *   approval  a recommendation is waiting for a person to approve it (nothing is sent until then)
 *   failed    the step was tried and failed, and nothing has made up for it
 *   waiting   it is scheduled and has not run yet
 *   none      nothing has been recorded for it: shown as "—", never as zero progress
 *
 * Ownership and distribution belong to the assignment engine; this only reads whether a lead has an owner. The people counted are
 * the form's attribution-eligible leads (no manual entry, no imported history, no merged duplicate) and the list a number opens
 * is built by the same `apply()`, so the number and the list are one rule.
 */
class FormAftercare
{
    public const STEPS = ['assign', 'notify', 'reach'];

    public const BUCKETS = ['done', 'approval', 'failed', 'waiting', 'none'];

    /** The history action types that make up each step. */
    private const TYPES = [
        'assign' => ['assign', 'hand_off'],
        'notify' => ['notify'],
        'reach' => ['send_whatsapp', 'send_email', 'ask_qualification', 'request_appointment', 'start_nurture', 'create_call_task'],
    ];

    /** @return array<string,mixed> */
    public function for(LandingForm $form, string $from, string $to): array
    {
        $total = $this->base($form, $from, $to)->count();
        $steps = [];

        foreach (self::STEPS as $step) {
            $case = $this->caseSql($step);
            $rows = $this->base($form, $from, $to)->reorder()->selectRaw("{$case} as bucket, count(*) as n")->groupBy('bucket')->pluck('n', 'bucket');

            $steps[$step] = ['total' => $total] + collect(self::BUCKETS)->mapWithKeys(fn (string $b) => [$b => $total > 0 ? (int) ($rows[$b] ?? 0) : null])->all();
        }

        return ['form' => ['id' => $form->uuid, 'name' => $form->name], 'range' => ['from' => $from, 'to' => $to], 'total' => $total, 'steps' => $steps];
    }

    /** The list behind one number: this form's eligible people in that state of that step. */
    public static function apply(Builder $query, LandingForm $form, string $step, string $bucket, ?string $from, ?string $to): Builder
    {
        return (new self)->narrow($query, $form, $from, $to)->whereRaw((new self)->caseSql($step).' = ?', [$bucket]);
    }

    /** @return Builder<Lead> */
    private function base(LandingForm $form, string $from, string $to): Builder
    {
        return $this->narrow(Lead::query(), $form, $from, $to);
    }

    private function narrow(Builder $query, LandingForm $form, ?string $from, ?string $to): Builder
    {
        return $query->where('leads.landing_form_id', $form->id)
            ->whereRaw(LeadCounters::rule('attribution_eligible'))
            ->when($from, fn ($q) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $from)))
            ->when($to, fn ($q) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $to)));
    }

    private function caseSql(string $step): string
    {
        $types = "'".implode("','", self::TYPES[$step])."'";
        $has = fn (string $results) => "exists (select 1 from automation_action_logs al where al.lead_id = leads.id and al.tenant_id = leads.tenant_id and al.action_type in ({$types}) and al.result in ({$results}))";
        $done = $has("'".Log::COMPLETED."','".Log::RECOVERED."'");
        $fact = match ($step) {
            'assign' => 'leads.assigned_to is not null',
            'reach' => 'leads.first_contact_at is not null',
            default => 'false',
        };

        return sprintf(
            "(case when (%s) or %s then 'done' when %s then 'approval' when %s then 'failed' when %s then 'waiting' else 'none' end)",
            $fact, $done,
            $has("'".Log::NEEDS_HUMAN."'"), $has("'".Log::FAILED."'"), $has("'".Log::WAITING."'"),
        );
    }
}
