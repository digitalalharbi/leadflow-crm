<?php

namespace App\Domain\Communications;

use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadNote;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything said with one person, in one list: WhatsApp, email and the team's internal notes, newest first.
 *
 * Built on the rows that already exist (`lead_messages`, `lead_notes`); nothing is copied. Each chip's number is the
 * length of the list it opens, because both come from the same two queries with the same filter. A note is never a
 * message to the customer and says so by its type; the page it is drawn on must not render it as one.
 */
class ContactTimeline
{
    public const KINDS = ['all', 'whatsapp', 'email', 'note'];

    /** Most rows read from one source for one page: the page is cut from the merge of two newest-first lists. */
    public const MAX_WINDOW = 600;

    /** @return array{0: Collection<int,array{type:string,at:Carbon,row:LeadMessage|LeadNote}>, 1: array<string,int>} */
    public function page(Lead $lead, string $kind, int $page, int $perPage): array
    {
        $window = min($page * $perPage, self::MAX_WINDOW);

        $messages = $kind === 'note' ? collect() : LeadMessage::query()
            ->where('lead_id', $lead->id)
            ->when(in_array($kind, ['whatsapp', 'email'], true), fn ($q) => $q->where('channel', $kind))
            ->with('user:id,uuid,name')
            ->latest('created_at')->latest('id')->limit($window)->get();

        $notes = in_array($kind, ['all', 'note'], true) ? LeadNote::query()
            ->where('lead_id', $lead->id)
            ->with('user:id,uuid,name')
            ->latest('created_at')->latest('id')->limit($window)->get() : collect();

        $rows = $messages->map(fn (LeadMessage $m) => ['type' => 'message', 'at' => $m->created_at, 'row' => $m])
            ->concat($notes->map(fn (LeadNote $n) => ['type' => 'note', 'at' => $n->created_at, 'row' => $n]))
            ->sortByDesc(fn (array $r) => $r['at']->getTimestamp() * 1000000 + (int) $r['row']->id)
            ->values()
            ->slice(($page - 1) * $perPage, $perPage)
            ->values();

        return [$rows, $this->counts($lead)];
    }

    /** The number each chip shows: what that chip's list holds. @return array<string,int> */
    public function counts(Lead $lead): array
    {
        $byChannel = LeadMessage::query()->where('lead_id', $lead->id)->toBase()
            ->selectRaw('channel, count(*) as total')->groupBy('channel')->pluck('total', 'channel');

        $whatsapp = (int) ($byChannel['whatsapp'] ?? 0);
        $email = (int) ($byChannel['email'] ?? 0);
        $notes = LeadNote::query()->where('lead_id', $lead->id)->count();

        return ['all' => $whatsapp + $email + $notes + (int) $byChannel->except(['whatsapp', 'email'])->sum(), 'whatsapp' => $whatsapp, 'email' => $email, 'note' => $notes];
    }
}
