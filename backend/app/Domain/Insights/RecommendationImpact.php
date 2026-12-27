<?php

namespace App\Domain\Insights;

use App\Models\RecommendedAction;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What became of the recommendations: how many were taken up, how many were carried out and, of those that
 * were measured, which way the figure moved afterwards. The figure moved after the action; nothing here says
 * the action moved it, and the answer says so (`causal` is always false). Counts only the recommendations the
 * asker may handle, inside the workspace the tenant scope already fixes. A group with nothing measured says
 * null, never a rate of zero.
 */
class RecommendationImpact
{
    /** @return array<string,mixed> */
    public function summary(User $user, int $days = 90): array
    {
        $rows = RecommendedAction::query()->where('created_at', '>=', now()->subDays($days))->get()
            ->filter(fn (RecommendedAction $a) => RecommendedActions::mayHandle($user, $a->action));

        $groups = $rows->groupBy('signal_kind')->map(fn ($g, $kind) => ['signal_kind' => (string) $kind] + $this->tally($g))->sortByDesc('proposed')->values()->all();

        return ['days' => $days, 'causal' => false] + $this->tally($rows) + ['by_signal' => $groups];
    }

    /** @param  Collection<int,RecommendedAction>  $rows @return array<string,mixed> */
    private function tally($rows): array
    {
        $by = fn (string $s) => $rows->where('status', $s)->count();
        $executed = $by(RecommendedAction::EXECUTED);
        $accepted = $by(RecommendedAction::APPROVED) + $executed;
        $decided = $accepted + $by(RecommendedAction::DISMISSED);
        $measured = $rows->filter(fn (RecommendedAction $a) => $a->status === RecommendedAction::EXECUTED && $a->measured_at !== null && $a->baseline !== null && $a->after !== null);
        $better = $measured->filter(fn ($a) => RecommendedActions::improved($a) === true)->count();
        $unchanged = $measured->filter(fn ($a) => $a->after === $a->baseline)->count();

        return [
            'proposed' => $rows->count(), 'accepted' => $accepted, 'executed' => $executed, 'dismissed' => $by(RecommendedAction::DISMISSED),
            'acceptance_pct' => $decided > 0 ? round($accepted / $decided * 100, 1) : null,
            'execution_pct' => $accepted > 0 ? round($executed / $accepted * 100, 1) : null,
            'measured' => $measured->count(), 'moved_right' => $better, 'unchanged' => $unchanged,
            'moved_wrong' => $measured->count() - $better - $unchanged,
        ];
    }
}
