<?php

namespace App\Domain\Pipeline;

use App\Domain\Leads\LeadCounters;
use App\Domain\Sales\SalesIntelligence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who wins and why leads are lost, over the leads that CLOSED.
 *
 * Takes a lead query that already carries the caller's filters, visibility and tenant scope. A win
 * rate is won ÷ (won + lost) of the same group, so a lead still open is in neither side: it has not
 * decided yet. A group with no closed lead has no rate (null, a dash), and `key` is exactly the value
 * the Leads list filter takes, so a row's counts equal the list they open.
 *
 * Leads with no platform or no campaign are left out of those two views rather than folded into an
 * invented "other"; nothing here is zero-filled.
 */
final class WinLossAnalysis
{
    private const MIN_CLOSED_FOR_RATE = 1;

    public function __construct(private Builder $leads) {}

    public function build(): array
    {
        return [
            'closed' => $this->closedTotals(),
            'source' => $this->by("nullif(leads.platform, '')"),
            'campaign' => $this->by("nullif(leads.campaign_name, '')"),
            'owner' => $this->owners(),
            'reason' => SalesIntelligence::lossReasons($this->leads, 8),
        ];
    }

    private function closedTotals(): array
    {
        $row = (clone $this->leads)->reorder()
            ->selectRaw("count(*) filter (where leads.status = 'won') as won, count(*) filter (where leads.status = 'lost') as lost")
            ->first();

        $won = (int) $row->won;
        $lost = (int) $row->lost;

        return ['won' => $won, 'lost' => $lost, 'win_rate' => LeadCounters::rate($won, $won + $lost)];
    }

    /** @param  string  $expression  a SQL expression over `leads` (never user input) @return list<array<string,mixed>> */
    private function by(string $expression): array
    {
        $rows = (clone $this->leads)->reorder()
            ->whereIn('leads.status', ['won', 'lost'])
            ->whereRaw("{$expression} is not null")
            ->selectRaw("{$expression} as dim, count(*) filter (where leads.status = 'won') as won, count(*) filter (where leads.status = 'lost') as lost")
            ->groupBy(DB::raw('1'))
            ->orderByRaw('count(*) desc')
            ->limit(30)
            ->toBase()
            ->get();

        return $rows->map(fn ($r) => $this->row((string) $r->dim, (string) $r->dim, (int) $r->won, (int) $r->lost))->all();
    }

    /** @return list<array<string,mixed>> */
    private function owners(): array
    {
        $rows = (clone $this->leads)->reorder()
            ->whereIn('leads.status', ['won', 'lost'])
            ->leftJoin('users', fn ($j) => $j->on('users.id', '=', 'leads.assigned_to')->on('users.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("users.uuid as owner_uuid, max(users.name) as owner_name, count(*) filter (where leads.status = 'won') as won, count(*) filter (where leads.status = 'lost') as lost")
            ->groupBy('users.uuid')
            ->orderByRaw('count(*) desc')
            ->limit(30)
            ->toBase()
            ->get();

        return $rows->map(fn ($r) => $this->row(
            $r->owner_uuid === null ? 'unassigned' : (string) $r->owner_uuid,
            $r->owner_uuid === null ? null : (string) $r->owner_name,
            (int) $r->won,
            (int) $r->lost,
        ))->all();
    }

    /** @return array<string,mixed> */
    private function row(string $key, ?string $label, int $won, int $lost): array
    {
        $closed = $won + $lost;

        return [
            'key' => $key,
            'label' => $label,
            'won' => $won,
            'lost' => $lost,
            'closed' => $closed,
            'win_rate' => $closed >= self::MIN_CLOSED_FOR_RATE ? LeadCounters::rate($won, $closed) : null,
        ];
    }
}
