<?php

namespace App\Domain\Agents;

use App\Domain\Actions\ActionGateway;
use App\Domain\Campaigns\CampaignMetrics;
use App\Domain\Notifications\AlertGate;
use App\Models\ActionProposal;
use App\Models\Campaign;
use App\Models\ClientRule;
use App\Models\MetricSnapshot;
use App\Models\User;
use App\Notifications\AgentAlertNotification;
use Carbon\CarbonImmutable;
use App\Support\WorkspaceDay;

/**
 * Moves what is left of a campaign's total budget to the campaign that does best against its own goal.
 *
 * It only asks: the move is one budget proposal through the gateway, waiting for a person inside Mohtam. Everything is
 * worked out here from the workspace's own stored figures, and nothing is sent to a model.
 *
 *  - Source: a campaign that has reached its total budget, or is paused with budget left. Its remainder is the ceiling.
 *  - Target: an active campaign of the same project that has a total spend limit of its own and has not reached it, has
 *    not ended, and beats the cost per qualified lead its project set; the one furthest under that goal wins.
 *    No target goal, no judgement: nothing is moved on a guess.
 *  - Size: the client's allowed daily change (and ceiling), spread over the target's days left, never more than the
 *    source's remainder or the target's own remainder.
 *  - Judged on completed days only: the window ends yesterday.
 */
class BudgetShift
{
    private const REACHED = 0.98;

    private const MIN_QUALIFIED = 3;

    public function __construct(private ActionGateway $gateway) {}

    /** @return list<ActionProposal> */
    public function propose(?CarbonImmutable $today = null): array
    {
        $today ??= WorkspaceDay::today();
        $yesterday = $today->subDay();

        $campaigns = Campaign::query()->whereNull('archived_at')->whereNotNull('external_id')->where('origin', 'sync')
            ->whereNotNull('lifetime_budget_minor')->whereIn('status', ['active', 'paused'])->get();

        if ($campaigns->count() < 2) {
            return [];
        }

        $spent = MetricSnapshot::query()->whereIn('campaign_id', $campaigns->pluck('id'))->where('date', '<=', $yesterday->toDateString())
            ->selectRaw('campaign_id, sum(spend_minor) as s')->groupBy('campaign_id')->pluck('s', 'campaign_id');
        $remaining = fn (Campaign $c) => max(0, (int) $c->lifetime_budget_minor - (int) ($spent[$c->id] ?? 0));
        $reached = fn (Campaign $c) => (int) ($spent[$c->id] ?? 0) >= (int) floor($c->lifetime_budget_minor * self::REACHED);

        $rows = collect((new CampaignMetrics(null, $yesterday->subDays(6)->startOfDay(), $yesterday->endOfDay()))->rows())->keyBy('id');
        $used = [];
        $out = [];

        foreach ($campaigns->filter(fn (Campaign $c) => $reached($c) || $c->status === 'paused') as $source) {
            $room = $remaining($source);

            if ($room <= 0) {
                continue;
            }

            $rules = ClientRule::for($source->project_id);
            $goal = $rules->target_cpql_minor ? $rules->target_cpql_minor / 100 : null;

            if ($goal === null) {
                continue;
            }

            $target = $campaigns
                ->filter(fn (Campaign $c) => $c->id !== $source->id && $c->project_id === $source->project_id && ! in_array($c->id, $used, true))
                ->filter(fn (Campaign $c) => $c->status === 'active' && ! $reached($c) && $c->daily_budget_minor && ($c->ends_at === null || $c->ends_at->gte($today)))
                ->filter(fn (Campaign $c) => ($rows[$c->uuid]['qualified'] ?? 0) >= self::MIN_QUALIFIED && ($rows[$c->uuid]['cpql'] ?? null) !== null && $rows[$c->uuid]['cpql'] <= $goal)
                ->sortBy(fn (Campaign $c) => $rows[$c->uuid]['cpql'] / $goal)->first();

            if ($target === null) {
                continue;
            }

            $pct = max(1, (int) ($rules->max_budget_change_pct ?: 20));
            $next = (int) floor($target->daily_budget_minor * (1 + $pct / 100));
            $next = $rules->daily_budget_ceiling_minor ? min($next, $rules->daily_budget_ceiling_minor) : $next;
            $days = $target->ends_at ? max(1, (int) $today->diffInDays($target->ends_at)) : 7;
            $cap = min($room, $remaining($target));
            $extra = min($next - $target->daily_budget_minor, intdiv($cap, $days));

            if ($extra <= 0) {
                continue;
            }

            $proposal = $this->gateway->propose([
                'action' => 'update_budget',
                'platform' => $target->platform,
                'campaign_id' => $target->id,
                'project_id' => $target->project_id,
                'payload' => ['daily_budget_minor' => $target->daily_budget_minor + $extra],
                'reason' => sprintf('«%s» وصلت حدها أو توقفت وبقي لها ما يمكن تحويله، و«%s» تحقق تكلفة مؤهل أفضل من هدفها وعندها حد إنفاق كلي.', $source->name, $target->name),
                'expected_impact' => sprintf('رفع الميزانية اليومية %d%% كحد أعلى، من المتبقي فقط، حتى نهاية الحملة.', (int) round($extra / $target->daily_budget_minor * 100)),
            ], null, 'campaign');

            $used[] = $target->id;
            $out[] = $proposal;

            if ($proposal->status === ActionProposal::PENDING && AlertGate::once("agent:budget_shift:{$proposal->id}")) {
                User::query()->inWorkspace()->managers()->get()->each(fn (User $u) => $u->notify(new AgentAlertNotification('campaign', 'تحويل ميزانية ينتظر موافقتك', sprintf('من «%s» إلى «%s» — لم يتغير شيء بعد.', $source->name, $target->name), '/campaigns')));
            }
        }

        return $out;
    }
}
