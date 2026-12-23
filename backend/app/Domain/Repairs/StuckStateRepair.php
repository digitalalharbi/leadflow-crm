<?php

namespace App\Domain\Repairs;

use App\Enums\ActivityType;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Leads whose stored state contradicts their own timeline, where the timeline is the evidence:
 *
 *  - still "new" and never contacted, though a person logged a call, a message or an email on it;
 *  - "won" or "lost" with no moment recorded, though the timeline holds the day it was closed;
 *  - "lost" with no reason. A reason is never invented: this is shown as needing a person, with nothing to apply.
 *
 * Imported history is out: its dates are the spreadsheet's, not ours to correct from a timeline that starts at the import.
 */
class StuckStateRepair extends RepairKind
{
    /** What counts as a person having contacted the lead. Automation is not a person's contact. */
    private const CONTACT = ['called', 'contacted', 'whatsapp_sent', 'email_sent'];

    public function key(): string
    {
        return 'stuck_state';
    }

    private function candidates(): Builder
    {
        $contact = "'".implode("','", self::CONTACT)."'";

        return Lead::query()->reorder()->whereNull('history_imported_at')->where(function ($q) use ($contact) {
            $q->whereRaw("(status = 'new' and first_contact_at is null and exists (select 1 from lead_activities a where a.lead_id = leads.id and a.user_id is not null and a.type in ({$contact})))")
                ->orWhereRaw("(status = 'won' and won_at is null)")
                ->orWhereRaw("(status = 'lost' and (lost_at is null or lost_reason_id is null))");
        });
    }

    public function scan(?string $cursor, int $limit): array
    {
        $leads = $this->candidates()->where('id', '>', (int) $cursor)->orderBy('id')->limit($limit)->get();
        $items = array_values(array_filter($leads->map(fn (Lead $l) => $this->proposal($l))->all()));

        return ['items' => $items, 'next' => $leads->count() === $limit ? (string) $leads->last()->id : null];
    }

    public function find(string $key): ?Proposal
    {
        $lead = $this->candidates()->where('uuid', $key)->first();

        return $lead ? $this->proposal($lead) : null;
    }

    private function proposal(Lead $lead): ?Proposal
    {
        $status = $lead->status?->value;
        $edits = [];
        $evidence = null;
        $manual = false;

        if ($status === 'new' && $lead->first_contact_at === null) {
            $contact = DB::table('lead_activities')->where('lead_id', $lead->id)->whereNotNull('user_id')->whereIn('type', self::CONTACT)
                ->selectRaw('min(created_at) as first, max(created_at) as last')->first();

            if ($contact?->first) {
                $edits[] = $this->edit($lead, 'first_contact_at', null, Edits::time($contact->first));
                $edits[] = $this->edit($lead, 'last_contact_at', $lead->last_contact_at ? Edits::time($lead->last_contact_at) : null, Edits::time($lead->last_contact_at && $lead->last_contact_at->gt($contact->last) ? $lead->last_contact_at : $contact->last));
                $edits[] = $this->edit($lead, 'status', 'new', 'contacted');
                $evidence = 'timeline_contact';
            }
        }

        if (in_array($status, ['won', 'lost'], true)) {
            $column = $status === 'won' ? 'won_at' : 'lost_at';
            $type = $status === 'won' ? [ActivityType::Won->value] : [ActivityType::Lost->value];

            if ($lead->{$column} === null) {
                $moment = DB::table('lead_activities')->where('lead_id', $lead->id)
                    ->where(fn ($q) => $q->whereIn('type', $type)->orWhere(fn ($q) => $q->where('type', ActivityType::StatusChanged->value)->whereRaw("meta->>'to' = ?", [$status])))
                    ->max('created_at');

                if ($moment) {
                    $edits[] = $this->edit($lead, $column, null, Edits::time($moment));
                    $evidence = 'timeline_closed';
                }
            }

            // Lost always needs a reason, and a reason is a person's judgement: never filled in by a repair.
            if ($status === 'lost' && $lead->lost_reason_id === null) {
                $manual = true;
            }
        }

        if ($edits === [] && ! $manual) {
            return null;
        }

        return new Proposal('stuck_state', $lead->uuid, (string) $lead->full_name, $edits, $edits !== [], $evidence ?? 'needs_person', ['status' => $status, 'needs_reason' => $manual]);
    }

    /** @return array{table:string,id:int,field:string,before:?string,after:?string} */
    private function edit(Lead $lead, string $field, ?string $before, ?string $after): array
    {
        return ['table' => 'leads', 'id' => $lead->id, 'field' => $field, 'before' => $before, 'after' => $after];
    }
}
