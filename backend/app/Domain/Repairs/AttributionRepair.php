<?php

namespace App\Domain\Repairs;

use App\Domain\Tracking\AttributionBackfill;
use App\Models\Lead;
use App\Models\User;

/**
 * Paid leads with no campaign, ad set or ad that their own stored evidence (the redacted payload, the payloads and
 * columns of their source events) can name. Reuses the attribution backfill; only blank columns are filled, and the
 * provider payload is read, never written.
 */
class AttributionRepair extends RepairKind
{
    private const LINKS = ['campaign_ref_id', 'ad_set_ref_id', 'ad_ref_id'];

    public function __construct(private AttributionBackfill $backfill) {}

    public function key(): string
    {
        return 'attribution';
    }

    public function scan(?string $cursor, int $limit): array
    {
        $leads = $this->backfill->candidates()->where('id', '>', (int) $cursor)->orderBy('id')->limit($limit)->get();
        $items = [];

        foreach ($leads as $lead) {
            if ($p = $this->proposal($lead)) {
                $items[] = $p;
            }
        }

        return ['items' => $items, 'next' => $leads->count() === $limit ? (string) $leads->last()->id : null];
    }

    public function find(string $key): ?Proposal
    {
        $lead = $this->backfill->candidates()->where('uuid', $key)->first();

        return $lead ? $this->proposal($lead) : null;
    }

    private function proposal(Lead $lead): ?Proposal
    {
        $run = $this->backfill->run($lead, false);

        if ($run['filled'] === [] && ! $run['linked']) {
            return null;
        }

        $edits = [];

        foreach ($run['filled'] as $field => $value) {
            $edits[] = ['table' => 'leads', 'id' => $lead->id, 'field' => $field, 'before' => null, 'after' => (string) $value];
        }

        // The campaign row the lead will be reported under: shown as a change of its own, written by the resolver.
        if ($run['linked']) {
            $edits[] = ['table' => 'leads', 'id' => $lead->id, 'field' => 'campaign_ref_id', 'before' => null, 'after' => null];
        }

        return new Proposal('attribution', $lead->uuid, (string) $lead->full_name, $edits, true, $run['from'], ['platform' => $lead->platform]);
    }

    public function apply(Proposal $proposal, User $by): ?array
    {
        $lead = $this->backfill->candidates()->where('uuid', $proposal->key)->first();

        if ($lead === null) {
            return null;
        }

        $fields = [...AttributionBackfill::COLUMNS, ...self::LINKS];
        $before = Edits::read('leads', $lead->id, (int) $lead->tenant_id, $fields);
        $this->backfill->run($lead, true);
        $edits = Edits::diff('leads', $lead->id, $before, Edits::read('leads', $lead->id, (int) $lead->tenant_id, $fields));

        return $edits === [] ? null : ['edits' => $edits, 'notes' => ['campaign_rows' => 'kept']];
    }
}
