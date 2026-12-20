<?php

namespace App\Domain\Sales;

use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who and when a sales figure is about: the one filter set every sales-intelligence number is computed under.
 *
 * `cohort()` is the leads that ARRIVED in the period (the rows behind every lead figure); `scope()` is the same
 * filters with no dates (the leads an automation action or a follow-up may belong to, whenever the lead arrived).
 * Both start from `Lead::query()`, so the workspace's tenant scope always applies, and from `visibleTo` when a
 * person is looking, so nobody is shown leads they may not open.
 */
final class SalesFilters
{
    /**
     * @param  list<string>  $platforms  the sources the figures are narrowed to; none means all of them
     */
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?int $projectId = null,
        public readonly ?int $partnerId = null,
        public readonly array $platforms = [],
        public readonly ?int $ownerId = null,
        public readonly ?User $viewer = null,
    ) {}

    /** The period before this one, the same length. */
    public function previous(): self
    {
        $days = (int) $this->from->startOfDay()->diffInDays($this->to->startOfDay()) + 1;
        $to = $this->from->subDay()->endOfDay();

        return new self($to->subDays($days - 1)->startOfDay(), $to, $this->projectId, $this->partnerId, $this->platforms, $this->ownerId, $this->viewer);
    }

    /** @return Builder<Lead> every lead that arrived in the period, within the filters */
    public function cohort(): Builder
    {
        return $this->scope()->whereBetween('leads.created_at', [$this->from, $this->to]);
    }

    /** @return Builder<Lead> the filters without the dates */
    public function scope(): Builder
    {
        return Lead::query()->reorder()
            ->when($this->viewer, fn ($q, User $user) => $q->visibleTo($user))
            ->when($this->projectId, fn ($q, $id) => $q->where('leads.project_id', $id))
            ->when($this->partnerId, fn ($q, $id) => $q->where('leads.partner_id', $id))
            ->when($this->platforms !== [], fn ($q) => $q->whereIn('leads.platform', $this->platforms))
            ->when($this->ownerId, fn ($q, $id) => $q->where('leads.assigned_to', $id));
    }

    /** Is anything narrower than "every lead in the workspace" in force? Then actions must belong to those leads. */
    public function narrowed(): bool
    {
        return $this->projectId !== null || $this->partnerId !== null || $this->platforms !== [] || $this->ownerId !== null
            || ($this->viewer !== null && ! $this->viewer->seesAllLeads());
    }

    /** Spend belongs to campaigns, never to a person: with an owner chosen there is no honest cost figure. */
    public function costsApply(): bool
    {
        return $this->ownerId === null;
    }
}
