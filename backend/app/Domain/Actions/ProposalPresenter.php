<?php

namespace App\Domain\Actions;

use App\Models\ActionProposal;
use App\Models\Lead;
use Illuminate\Support\Collection;

/** One shape for a proposal, wherever it is shown — the inbox, a chat reply, a WhatsApp page. */
final class ProposalPresenter
{
    /**
     * Many at once: the leads of all their campaigns are counted in one grouped query, so a page of proposals costs what one does.
     *
     * @param  Collection<int, ActionProposal>  $proposals
     * @return list<array<string, mixed>>
     */
    public static function many(Collection $proposals): array
    {
        $counts = ProposalWhy::countsFor($proposals->map(fn (ActionProposal $p) => $p->campaign?->id)->filter()->unique()->values()->all());

        return $proposals->map(fn (ActionProposal $p) => self::present($p, $p->campaign ? ($counts[$p->campaign->id] ?? ProposalWhy::NO_LEADS) : null))->values()->all();
    }

    /** @param array{tied:int,leads:int,qualified:int}|null $counts the campaign's lead counts when already read; null reads them here */
    public static function present(ActionProposal $p, ?array $counts = null): array
    {
        $p->loadMissing(['campaign', 'adSet', 'ad', 'proposer', 'decider', 'log', 'outcome']);

        return [
            'id' => $p->uuid,
            'action' => $p->action,
            'platform' => $p->platform,
            'status' => $p->status,
            'payload' => $p->payload ?? [],
            'reason' => $p->reason,
            'expected_impact' => $p->expected_impact,
            'proposed_by' => $p->proposed_by,
            'agent' => $p->agent,
            'proposer' => $p->proposer?->name,
            'decider' => $p->decider?->name,
            'decided_at' => $p->decided_at?->toIso8601String(),
            'decision_note' => $p->decision_note,
            // manual: a person said yes in the inbox · self: the safe self-approve mode let it through
            'approval' => $p->approval ?? ActionProposal::MANUAL,
            'policy' => $p->policy ?? ['allowed' => true, 'blocks' => [], 'warnings' => [], 'limits' => []],
            'error' => $p->error,
            'executed_at' => $p->executed_at?->toIso8601String(),
            // Carried out against the stand-in, not the platform: recorded, never sent.
            'sandbox' => $p->log->contains(fn ($entry) => ($entry->response['sandbox'] ?? false) === true),
            'created_at' => $p->created_at?->toIso8601String(),
            'campaign' => $p->campaign ? ['id' => $p->campaign->uuid, 'name' => $p->campaign->name, 'daily_budget_minor' => $p->campaign->daily_budget_minor] : null,
            'ad_set' => $p->adSet?->name,
            'ad' => $p->ad?->name,
            'effect' => self::effect($p, $counts),
            'why' => ProposalWhy::for($p, $counts),
            'outcome' => ProposalOutcomes::present($p),
        ];
    }

    /**
     * What approving would change, worked out here from the workspace's own rows, never from the proposer's words:
     * the budget before and after, the status before and after, and how many customers are tied to the campaign. Nothing
     * has been carried out; a person approves inside Mohtam. Spends, changes access or touches customers: all wait.
     *
     * @param  array{tied:int,leads:int,qualified:int}|null  $counts
     * @return array{kind:string,spends:bool,customers_tied:int,from:?int,to:?int,change_pct:?float,status_from:?string,status_to:?string}
     */
    public static function effect(ActionProposal $p, ?array $counts = null): array
    {
        $campaign = $p->campaign;
        $payload = $p->payload ?? [];
        $from = $campaign?->daily_budget_minor;
        $to = $p->action === 'update_budget' && isset($payload['daily_budget_minor']) ? (int) $payload['daily_budget_minor'] : null;
        $statusTo = match ($p->action) {
            'pause' => 'paused',
            'resume' => 'active',
            default => null,
        };

        return [
            'kind' => $p->action,
            'spends' => in_array($p->action, ['update_budget', 'resume', 'create_campaign', 'duplicate_ad_set', 'create_ad', 'schedule'], true),
            'customers_tied' => $campaign ? $counts['tied'] ?? Lead::query()->where('campaign_ref_id', $campaign->id)->count() : 0,
            'from' => $to !== null ? $from : null,
            'to' => $to,
            'change_pct' => $to !== null && $from ? round(($to - $from) / $from * 100, 1) : null,
            'status_from' => $statusTo !== null ? $campaign?->status : null,
            'status_to' => $statusTo,
        ];
    }
}
