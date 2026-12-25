<?php

namespace App\Domain\Communications;

use App\Domain\Inbox\InboxThreads;
use App\Domain\Messaging\FailureReasons;
use App\Enums\IntegrationProvider;
use App\Enums\MessageStatus;
use App\Models\Integration;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\User;
use App\Models\WhatsappManualReview;
use App\Models\WslaEvent;

/**
 * What the communications centre asks a person to do, as one list of decision cards.
 *
 * Each card is a question and its answer, never prose: what happened (a code and a number), what is required (a code
 * and whose move it is), and where the action lives. A number is the length of the list its link opens — the
 * conversation figures are read through the same `InboxThreads::latestFor` the inbox itself uses, so a card and the
 * list behind it cannot disagree. A figure that cannot be measured for this person is `null` (shown as a dash), never
 * zero, and a card the person has no business with is left out rather than shown empty.
 *
 * Everything runs under the signed-in workspace's tenant scope and the viewer's own lead visibility.
 */
class CentreBoard
{
    /** A conversation waiting longer than this is late. */
    public const LATE_MINUTES = 24 * 60;

    public function __construct(private InboxThreads $threads, private ChannelStatus $channels) {}

    /** @return array{cards: list<array<string,mixed>>, attention: int} */
    public function report(User $user): array
    {
        $channels = $this->channels->report($user);
        $manager = $user->seesAllLeads();

        $cards = [
            $this->waiting($user),
            $manager ? $this->unassigned($user) : null,
            $manager ? $this->approvals((int) $channels['approvals']['waiting']) : null,
            $manager ? $this->placing() : null,
            $this->failed($user),
            $manager ? $this->campaigns() : null,
            $user->isAdmin() ? $this->reviews() : null,
            $this->whatsapp($channels['whatsapp']),
            $this->email($channels['email'], $user->isAdmin()),
        ];

        $cards = array_values(array_filter($cards));

        return [
            'cards' => $cards,
            // How many cards ask for something now: the centre's own badge.
            'attention' => count(array_filter($cards, fn (array $c) => $c['tone'] !== 'ok')),
        ];
    }

    private function open(User $user, bool $unassigned = false)
    {
        return $this->threads->whereState($this->threads->latestFor($user, false, $unassigned), 'open');
    }

    /** @return array<string,mixed> */
    private function waiting(User $user): array
    {
        $q = $this->open($user)->where('direction', 'inbound');
        $count = (clone $q)->count();
        $oldest = $count > 0 ? (clone $q)->reorder()->min('lead_messages.created_at') : null;
        $minutes = $oldest ? (int) max(0, now()->diffInMinutes($oldest, true)) : null;

        return $this->card('waiting', 'all', $count === 0 ? 'ok' : ($minutes !== null && $minutes >= self::LATE_MINUTES ? 'blocked' : 'attention'), $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'customers_wait', 'n' => $count, 'minutes' => $minutes],
            'required' => $count === 0 ? null : ['code' => 'reply', 'actor' => 'rep'],
            'to' => '/inbox?show=awaiting',
        ]);
    }

    /** @return array<string,mixed> */
    private function unassigned(User $user): array
    {
        $count = $this->open($user, true)->count();

        return $this->card('unassigned', 'all', $count === 0 ? 'ok' : 'attention', $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'no_owner', 'n' => $count],
            'required' => $count === 0 ? null : ['code' => 'assign', 'actor' => 'admin'],
            'to' => '/inbox?who=unassigned',
        ]);
    }

    /** @return array<string,mixed> */
    private function approvals(int $waiting): array
    {
        return $this->card('approvals', 'all', $waiting === 0 ? 'ok' : 'attention', $waiting, [
            'happened' => ['code' => $waiting === 0 ? 'clear' : 'drafts_wait', 'n' => $waiting],
            'required' => $waiting === 0 ? null : ['code' => 'approve', 'actor' => 'admin'],
            'to' => '/inbox?tab=approvals',
        ]);
    }

    /** @return array<string,mixed> */
    private function placing(): array
    {
        $count = WslaEvent::query()->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->count();

        return $this->card('placing', 'whatsapp', $count === 0 ? 'ok' : 'attention', $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'replies_unplaced', 'n' => $count],
            'required' => $count === 0 ? null : ['code' => 'place', 'actor' => 'admin'],
            'to' => '/inbox?tab=conversations',
        ]);
    }

    /** Messages that did not leave in the last week, apart from demo-provider ones that never meant to. @return array<string,mixed> */
    private function failed(User $user): array
    {
        $base = fn () => LeadMessage::query()
            ->where('direction', 'outbound')->where('status', MessageStatus::Failed->value)
            ->where('created_at', '>=', now()->subDays(7))
            ->whereNotIn('provider', ['mock', 'log'])
            ->whereHas('lead', fn ($lead) => $lead->visibleTo($user));

        $count = $base()->count();

        // Why they did not leave, biggest first: one slice per reason, each with whose move it is. The card's one
        // action is the fix for the biggest slice, so a person is never asked to read 441 rows to know what to do.
        $slices = $count === 0 ? [] : $base()->toBase()
            ->selectRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' as reason, count(*) as total')
            ->groupBy('reason')->orderByDesc('total')->limit(4)->get()
            ->map(fn ($row) => ['group' => $row->reason, 'kind' => FailureReasons::kindOf($row->reason), 'actor' => FailureReasons::actorOf($row->reason), 'count' => (int) $row->total])
            ->values()->all();

        return $this->card('failed', 'all', $count === 0 ? 'ok' : 'blocked', $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'not_delivered', 'n' => $count],
            'required' => $count === 0 ? null : ['code' => 'fix_or_retry', 'actor' => $slices[0]['actor'] ?? 'rep'],
            'slices' => $slices,
            'to' => '/inbox?tab=delivery',
        ]);
    }

    /** @return array<string,mixed> */
    private function campaigns(): array
    {
        $count = MessageCampaign::query()->where('status', 'draft')->count();

        return $this->card('campaigns', 'email', $count === 0 ? 'ok' : 'attention', $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'audience_unapproved', 'n' => $count],
            'required' => $count === 0 ? null : ['code' => 'approve_audience', 'actor' => 'admin'],
            'to' => '/inbox?tab=campaigns',
        ]);
    }

    /** @return array<string,mixed> */
    private function reviews(): array
    {
        $count = WhatsappManualReview::query()->where('status', WhatsappManualReview::OPEN)->count();

        return $this->card('reviews', 'whatsapp', $count === 0 ? 'ok' : 'blocked', $count, [
            'happened' => ['code' => $count === 0 ? 'clear' : 'outcome_unknown', 'n' => $count],
            'required' => $count === 0 ? null : ['code' => 'resolve_review', 'actor' => 'admin'],
            'to' => '/integrations',
        ]);
    }

    /** @param array<string,mixed> $wa @return array<string,mixed> */
    private function whatsapp(array $wa): array
    {
        $state = (string) $wa['state'];
        $tone = match ($state) {
            'configured' => 'ok',
            'sandbox' => 'attention',
            default => 'blocked',
        };

        return $this->card('whatsapp', 'whatsapp', $tone, null, [
            'happened' => ['code' => 'state_'.$state, 'n' => null],
            'required' => $tone === 'ok' ? null : ['code' => $state === 'sandbox' ? 'connect_real' : 'connect', 'actor' => 'admin'],
            'to' => '/integrations',
            'state' => $state,
            'provider' => $wa['label'] ?? null,
        ]);
    }

    /** @param array<string,mixed> $email @return array<string,mixed> */
    private function email(array $email, bool $admin): array
    {
        $state = (string) $email['state'];
        // A mailbox that must be authorised again is the quiet way email stops: the send leaves by the next door.
        $reconnect = $admin ? Integration::query()
            ->whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])
            ->where('status', Integration::ERROR)->count() : 0;

        $tone = $reconnect > 0 ? 'blocked' : match ($state) {
            'configured' => 'ok',
            'sandbox' => 'attention',
            default => 'blocked',
        };
        $code = $reconnect > 0 ? 'mailbox_reconnect' : 'state_'.$state;

        return $this->card('email', 'email', $tone, null, [
            'happened' => ['code' => $code, 'n' => $reconnect > 0 ? $reconnect : null],
            'required' => $tone === 'ok' ? null : ['code' => $reconnect > 0 ? 'reconnect' : ($state === 'sandbox' ? 'connect_real' : 'connect'), 'actor' => 'admin'],
            'to' => '/integrations',
            'state' => $state,
            'replies_tracked' => (bool) $email['replies_tracked'],
        ]);
    }

    /** @param array<string,mixed> $rest @return array<string,mixed> */
    private function card(string $key, string $channel, string $tone, ?int $count, array $rest): array
    {
        return ['key' => $key, 'channel' => $channel, 'tone' => $tone, 'count' => $count] + $rest;
    }
}
