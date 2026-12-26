<?php

namespace App\Domain\Messaging;

use App\Enums\MessageStatus;
use App\Models\LeadMessage;
use App\Services\Email\EmailManager;
use App\Services\Whatsapp\WhatsappManager;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a messaging channel can really carry a message right now, read from what really happened to the last ones.
 *
 * A saved password or token only proves somebody typed it. The channel is "down" when real sends keep failing for a
 * reason that belongs to the company's own set-up (a refused mail login, a revoked WhatsApp token) and nothing has
 * gone through since. It is measured per workspace from `lead_messages` under the tenant scope, stores nothing, and
 * heals on its own: one message that goes through, or the integration being saved again, ends it.
 *
 *   ok        nothing says otherwise (a channel that was never used is `ok` here; "never proven" is the health report's word)
 *   down      at least {@see self::THRESHOLD} set-up failures in {@see self::WINDOW_HOURS}h and no success after the last one
 *
 * `blocking` is what automation reads: while the last failure is under {@see self::PROBE_MINUTES} old nothing is
 * started; after that one attempt may go as a probe, and if it fails the wait starts again. Campaigns are stricter and
 * read `state` only: a mass send is never a probe. Sandbox providers (mock, log) are not channels and never count.
 */
class ChannelHealth
{
    public const THRESHOLD = 2;

    public const WINDOW_HOURS = 48;

    public const PROBE_MINUTES = 30;

    /** The failure groups that mean the channel itself is broken, not one message, one number or one template. */
    private const DOWN_GROUPS = ['mail_credentials', 'whatsapp_not_connected'];

    /**
     * The one question automation asks before a step: is this channel stopped for it? Null means go on. While the last failure
     * is recent nothing goes; after the wait exactly one step takes the probe token and goes, and the rest keep waiting until
     * that one has landed (a success heals the channel, a failure starts the wait again).
     *
     * @return array{state:string, blocking:bool, group:?string, actor:?string, failures:int, proven:bool, last_success_at:?string, last_failure_at:?string}|null
     */
    public function stops(string $channel): ?array
    {
        $health = $this->read($channel);

        if ($health['state'] !== 'down') {
            return null;
        }

        if ($health['blocking']) {
            return $health;
        }

        $tenant = app(TenantContext::class)->get()?->id ?? 'none';

        return Cache::add("channel-probe:{$tenant}:{$channel}", 1, now()->addMinutes(self::PROBE_MINUTES)) ? null : $health;
    }

    /** @var array<string,array<string,mixed>> per channel, for the length of one request or job */
    private array $memo = [];

    public function __construct(private readonly WhatsappManager $whatsapp, private readonly EmailManager $email) {}

    /**
     * Must run inside the workspace's context: the queries are tenant-scoped.
     *
     * @param  'whatsapp'|'email'  $channel
     * @return array{state:string, blocking:bool, group:?string, actor:?string, failures:int, proven:bool, last_success_at:?string, last_failure_at:?string}
     */
    public function read(string $channel): array
    {
        $tenant = app(TenantContext::class)->get()?->id ?? 'none';

        return $this->memo[$tenant.':'.$channel] ??= $this->measure($channel);
    }

    /** @return array{state:string, blocking:bool, group:?string, actor:?string, failures:int, proven:bool, last_success_at:?string, last_failure_at:?string} */
    private function measure(string $channel): array
    {
        $real = fn ($q) => $q->where(fn ($w) => $w->whereNull('provider')->orWhereNotIn('provider', ['mock', 'log']));

        $lastSuccess = LeadMessage::query()->outbound()->where('channel', $channel)
            ->whereIn('status', [MessageStatus::Sent->value, MessageStatus::Delivered->value, MessageStatus::Read->value])
            ->tap($real)->max('sent_at');

        $integration = $channel === 'email' ? $this->email->integration() : $this->whatsapp->integration();

        // Saving the connection again is a new attempt: older failures belong to the old credentials.
        $floor = collect([
            Carbon::now()->subHours(self::WINDOW_HOURS),
            $lastSuccess ? Carbon::parse($lastSuccess) : null,
            $integration?->updated_at,
        ])->filter()->max();

        $rows = LeadMessage::query()->outbound()->where('channel', $channel)
            ->where('status', MessageStatus::Failed->value)->tap($real)
            ->where('failed_at', '>', $floor)
            ->selectRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' as reason, count(*) as total, max(failed_at) as last')
            ->groupBy('reason')->get()
            ->filter(fn ($r) => in_array($r->reason, self::DOWN_GROUPS, true));

        $failures = (int) $rows->sum('total');
        $top = $rows->sortByDesc('total')->first();
        $last = $rows->max('last');
        $down = $failures >= self::THRESHOLD && $top !== null;

        // Working now: a real message went out after the last one that failed. Older failures stay counted, apart.
        $lastFailed = LeadMessage::query()->outbound()->where('channel', $channel)
            ->where('status', MessageStatus::Failed->value)->tap($real)->max('failed_at');
        $proven = $lastSuccess !== null && ($lastFailed === null || Carbon::parse($lastSuccess)->gte(Carbon::parse($lastFailed)));

        return [
            'proven' => $proven,
            'state' => $down ? 'down' : 'ok',
            'blocking' => $down && $last !== null && Carbon::parse($last)->gt(now()->subMinutes(self::PROBE_MINUTES)),
            'group' => $down ? $top->reason : null,
            'actor' => $down ? FailureReasons::actorOf($top->reason, $channel === 'email' && $this->email->isLive($integration)) : null,
            'failures' => $down ? $failures : 0,
            'last_success_at' => $lastSuccess ? Carbon::parse($lastSuccess)->toIso8601String() : null,
            'last_failure_at' => $down && $last !== null ? Carbon::parse($last)->toIso8601String() : null,
        ];
    }
}
