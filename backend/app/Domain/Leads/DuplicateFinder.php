<?php

namespace App\Domain\Leads;

use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Other records that may be the same person as this one.
 *
 * The matcher that runs on arrival is deliberately strict and stops at the
 * first hit; this runs afterwards, on request, and is allowed to be wider
 * because a human decides. It still never guesses from a name: the evidence is
 * the provider's own submission id, an email, or a phone number written
 * differently (+9665… and 05… are one line, and the index only knows one form).
 */
class DuplicateFinder
{
    /** @return Collection<int,array<string,mixed>> */
    public function for(Lead $lead, int $limit = 5, ?User $viewer = null): Collection
    {
        $found = [];

        // Asked for a person, only what that person may see: a match in another project is not theirs to read.
        $reachable = $viewer === null ? null : fn (int $id) => Lead::query()->visibleTo($viewer)->whereKey($id)->exists();

        $add = function (Lead $other, string $reason) use (&$found, $lead, $reachable) {
            if ($other->id === $lead->id || ($reachable !== null && ! $reachable($other->id))) {
                return;
            }

            // The same person (one contact) asking about another project is a second opportunity, not a duplicate (see relatedOpportunities).
            if ($lead->contact_id !== null && $other->contact_id === $lead->contact_id && $other->project_id !== null && $lead->project_id !== null && $other->project_id !== $lead->project_id) {
                return;
            }
            $found[$other->id] ??= ['lead' => $other, 'reasons' => []];
            $found[$other->id]['reasons'][] = $reason;
        };

        $providerIds = LeadSourceEvent::withoutGlobalScopes()->where('lead_id', $lead->id)->whereNotNull('provider_lead_id')->pluck('provider_lead_id');

        if ($providerIds->isNotEmpty() || filled($lead->provider_lead_id)) {
            $others = LeadSourceEvent::withoutGlobalScopes()
                ->where('tenant_id', $lead->tenant_id)->where('lead_id', '!=', $lead->id)
                ->whereIn('provider_lead_id', $providerIds->push($lead->provider_lead_id)->filter()->unique()->all())
                ->pluck('lead_id')->unique();

            Lead::withoutGlobalScopes()->whereIn('id', $others)->where('tenant_id', $lead->tenant_id)->whereNull('deleted_at')->get()
                ->each(fn (Lead $other) => $add($other, 'provider_lead_id'));
        }

        if (filled($lead->email)) {
            Lead::withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->whereNull('deleted_at')->where('id', '!=', $lead->id)
                ->whereRaw('lower(email) = ?', [mb_strtolower(trim($lead->email))])->get()
                ->each(fn (Lead $other) => $add($other, 'email'));
        }

        $tail = $this->tail($lead->phone_normalized ?: $lead->phone);
        if ($tail !== null) {
            Lead::withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->whereNull('deleted_at')->where('id', '!=', $lead->id)
                ->whereRaw("right(regexp_replace(coalesce(phone_normalized, phone, ''), '[^0-9]', '', 'g'), 9) = ?", [$tail])->get()
                ->each(fn (Lead $other) => $add($other, 'phone'));
        }

        return collect($found)
            ->sortByDesc(fn (array $row) => count($row['reasons']))
            ->take($limit)
            ->map(fn (array $row) => [
                'id' => $row['lead']->uuid,
                'name' => $row['lead']->full_name,
                'phone' => $row['lead']->phone_normalized ?? $row['lead']->phone,
                'email' => $row['lead']->email,
                'status' => $row['lead']->status?->value,
                'platform' => $row['lead']->platform,
                'campaign' => $row['lead']->campaign_name,
                'created_at' => $row['lead']->created_at?->toIso8601String(),
                'reasons' => array_values(array_unique($row['reasons'])),
            ])
            ->values();
    }

    /**
     * The same person's other opportunities: their leads in other projects. Never offered for merging.
     *
     * @return Collection<int,array<string,mixed>>
     */
    public function relatedOpportunities(Lead $lead, ?User $viewer = null): Collection
    {
        if ($lead->contact_id === null) {
            return collect();
        }

        return $this->relatedQuery($lead, $viewer)
            ->with('project:id,uuid,name')->orderByDesc('id')->limit(20)->get()
            ->map(fn (Lead $o) => ['id' => $o->uuid, 'project' => $o->project?->name, 'project_id' => $o->project?->uuid, 'status' => $o->status?->value, 'created_at' => $o->created_at?->toIso8601String()]);
    }

    /**
     * The sales of one person: every won opportunity they have, this lead included, with what it closed for, when and who closed
     * it. Only the ones the viewer may open, so a rep sees their own customers' sales and nobody else's.
     *
     * @return Collection<int,array<string,mixed>>
     */
    public function salesOf(Lead $lead, ?User $viewer = null): Collection
    {
        return Lead::query()
            ->where(fn ($q) => $q->where('id', $lead->id)->when($lead->contact_id !== null, fn ($w) => $w->orWhere('contact_id', $lead->contact_id)))
            ->where('status', 'won')
            ->when($viewer !== null, fn ($q) => $q->visibleTo($viewer))
            ->with(['project:id,uuid,name', 'assignee:id,uuid,name'])->orderByDesc('won_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (Lead $o) => [
                'id' => $o->uuid, 'project' => $o->project?->name, 'amount' => $o->deal_value_minor === null ? null : $o->deal_value_minor / 100,
                'won_at' => $o->won_at?->toIso8601String(), 'owner' => $o->assignee?->name,
            ]);
    }

    /** How many opportunities the viewer may open for this person: the number the card states, whatever the list shows. */
    public function relatedTotal(Lead $lead, ?User $viewer = null): int
    {
        return $lead->contact_id === null ? 0 : $this->relatedQuery($lead, $viewer)->count();
    }

    private function relatedQuery(Lead $lead, ?User $viewer)
    {
        return Lead::query()->where('contact_id', $lead->contact_id)->where('id', '!=', $lead->id)
            ->when($viewer !== null, fn ($q) => $q->visibleTo($viewer));
    }

    /** The last nine digits: what is left of a Saudi mobile once the country code and trunk zero are gone. */
    private function tail(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }
}
