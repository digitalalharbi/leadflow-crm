<?php

namespace App\Domain\Automation;

use App\Enums\LeadStatus;
use App\Models\AutomationRule;
use App\Models\Lead;

/**
 * A rule that is still being drawn, against a lead that was never saved.
 *
 * The designer's "try it": the author picks a few facts (stage, source, whether there is a phone, how long ago it
 * arrived, the outcome just recorded) and sees which conditions hold and what each action would do. The lead is a
 * plain in-memory model and the rule is never stored, so nothing is written, queued, sent or logged — only the
 * read-only checks of {@see RuleDryRun} run. Everything the sample may carry is an allow-list; a key it does not
 * know is ignored.
 */
class DraftDryRun
{
    /** Sample key => lead attribute it fills. Anything not listed here is dropped. */
    private const FACTS = [
        'status' => 'status', 'platform' => 'platform', 'source' => 'source', 'provider' => 'provider', 'city' => 'city',
        'score' => 'score', 'budget_min' => 'budget_min', 'budget_max' => 'budget_max',
        'campaign_name' => 'campaign_name', 'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign',
        'interest_level' => 'interest_level', 'interest_score' => 'interest_score', 'is_priority' => 'is_priority',
        'purchase_timeline' => 'purchase_timeline', 'financing_status' => 'financing_status',
    ];

    public function __construct(private RuleDryRun $dryRun) {}

    /**
     * @param  array<string,mixed>  $draft  the validated rule form (trigger, conditions, actions, ...)
     * @param  array<string,mixed>  $sample  facts of the pretend lead
     * @param  array<string,mixed>  $event  what the pretend event carries (outcome, no_reply_minutes)
     * @return array<string,mixed>
     */
    public function run(array $draft, array $sample, array $event = []): array
    {
        $rule = new AutomationRule([
            'name' => (string) ($draft['name'] ?? 'مسودة'),
            'trigger' => (string) ($draft['trigger'] ?? ''),
            'conditions' => $draft['conditions'] ?? [],
            'condition_match' => $draft['condition_match'] ?? ConditionEvaluator::MATCH_ALL,
            'actions' => $draft['actions'] ?? [],
            'else_actions' => $draft['else_actions'] ?? [],
            'mode' => $draft['mode'] ?? AutomationRule::MODE_AUTO,
            'daily_action_cap' => $draft['daily_action_cap'] ?? null,
        ]);

        $lead = $this->pretendLead($sample);
        $context = array_intersect_key($event, array_flip(['outcome', 'no_reply_minutes', 'channel', 'to', 'from']));

        $result = $this->dryRun->run($rule, $lead, $context);

        // The daily ceiling is counted against a stored rule; a draft has none to count.
        $result['cap'] = ['cap' => $rule->daily_action_cap, 'used' => 0, 'reached' => false];
        $result['draft'] = true;
        $result['lead'] = ['id' => null, 'name' => 'عميل تجريبي', 'status' => $lead->status?->value, 'sample' => true];

        return $result;
    }

    private function pretendLead(array $sample): Lead
    {
        $lead = new Lead;
        $facts = [];

        foreach (self::FACTS as $key => $column) {
            if (array_key_exists($key, $sample)) {
                $facts[$column] = $sample[$key];
            }
        }

        $status = LeadStatus::tryFrom((string) ($sample['status'] ?? '')) ?? LeadStatus::New;
        $facts['status'] = $status;

        $lead->forceFill($facts);
        $lead->full_name = 'عميل تجريبي';

        // Contact facts are only "has one or not": the sample never carries a real number or address.
        if ($sample['has_phone'] ?? true) {
            $lead->phone_normalized = '+966500000000';
        }

        if ($sample['has_email'] ?? false) {
            $lead->email = 'sample@example.test';
        }

        if ($sample['has_whatsapp'] ?? false) {
            $lead->whatsapp = '+966500000000';
        }

        if (($sample['was_contacted'] ?? false) || ($sample['has_replied'] ?? false)) {
            $lead->first_contact_at = now()->subMinutes(30);
        }

        if ($sample['has_replied'] ?? false) {
            $lead->first_response_at = now()->subMinutes(10);
        }

        $lead->created_at = now()->subMinutes(max(0, (int) ($sample['minutes_since_created'] ?? 5)));
        $lead->tenant_id = auth()->user()?->tenant_id;

        return $lead;
    }
}
