<?php

namespace App\Domain\Integrations;

use App\Domain\Access\Permissions;
use App\Domain\Campaigns\AdOAuth;
use App\Domain\Mail\EmailDeliveries;
use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Messaging\ChannelHealth;
use App\Enums\IntegrationProvider;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\SyncSheetSource;
use App\Models\AdConnection;
use App\Models\AutomationRule;
use App\Models\EmailDelivery;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadSourceEvent;
use App\Models\MessageCampaign;
use App\Models\Project;
use App\Models\PullFailure;
use App\Models\SheetSource;
use App\Models\SheetSyncRun;
use App\Models\WebhookDelivery;
use App\Models\WebhookLog;
use App\Models\WebhookSubscription;
use App\Services\Integrations\LeadPuller;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One board for every channel: how each is doing, what failed, and the one way to try again.
 *
 * It reads; it owns no state of its own. Health, the ladder and the pull schedule come from
 * `IntegrationHealthReport`, the failures from the tables that already record them, and a retry goes
 * through the same server path the screen of that channel uses (a pull, a sheet sync, an email
 * delivery retry, a webhook replay). Everything here runs under the tenant scope, so a company sees
 * only its own channels and failures, and an id from another company is simply not found.
 */
class IntegrationHub
{
    /** Failures listed per source, so one noisy channel cannot bury the rest. */
    private const PER_SOURCE = 40;

    /** The most one bulk retry accepts. */
    public const MAX_BULK = 50;

    public function __construct(private IntegrationHealthReport $health, private ConnectionTruth $truth) {}

    /**
     * What the header of the integrations centre says in five numbers: leads that came in through a source in the period, the last
     * time any source got one in,. Counts only; a source that never received anything
     * gives null, never zero.
     *
     * @return array{days:int,received:int,last_received_at:?string}
     */
    public function summary(int $days = 30): array
    {
        $accepted = WebhookLog::query()->where('status', 'accepted');
        $received = (clone $accepted)->where('received_at', '>=', now()->subDays($days))->count();
        $last = (clone $accepted)->max('received_at');

        return [
            'days' => $days,
            'received' => $received,
            'last_received_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
        ];
    }

    /**
     * The board's one answer, counted here from every channel of the workspace so no screen recounts a page of them: how many are
     * connected, how many really receive, how many wait for the platform's keys (one shared state, never one per channel), the
     * rows that need a person (failing, reconnect, expiring) worst first, and the readiness share, which is null while nothing is
     * connected: a service nobody linked has no readiness, so no "0%" is ever drawn for it.
     *
     * @param  array<int,array<string,mixed>>  $channels
     * @return array<string,mixed>
     */
    public function command(array $channels, int $days = 30): array
    {
        $connected = array_values(array_filter($channels, fn ($c) => ($c['status'] ?? null) === 'connected' || (($c['status'] ?? null) === null && ($c['tone'] ?? null) === 'ok')));
        $receiving = array_values(array_filter($connected, fn ($c) => ($c['rows_in'] ?? 0) > 0 && ($c['failed'] ?? 0) === 0));
        $waiting = array_values(array_filter($channels, fn ($c) => ($c['status'] ?? null) === 'awaiting_credentials' || (($c['oauth_available'] ?? null) === false && ($c['status'] ?? null) !== 'connected')));
        $rank = ['failing' => 0, 'reconnect' => 1, 'backing_off' => 2, 'expiring' => 3];
        $issues = array_values(array_filter($channels, fn ($c) => isset($rank[$c['status'] ?? '']) || ($c['failed'] ?? 0) > 0));
        usort($issues, fn ($a, $b) => [$rank[$a['status'] ?? ''] ?? 9, -($a['failed'] ?? 0)] <=> [$rank[$b['status'] ?? ''] ?? 9, -($b['failed'] ?? 0)]);

        return [
            'total' => count($channels),
            'connected' => count($connected),
            'receiving' => count($receiving),
            'readiness' => $connected === [] ? null : (int) round(count($receiving) / count($connected) * 100),
            'waiting_owner' => count($waiting),
            'waiting_owner_keys' => array_column($waiting, 'key'),
            'issues' => array_map(fn ($c) => ['key' => $c['key'], 'status' => $c['status'] ?? null, 'failed' => (int) ($c['failed'] ?? 0)], array_slice($issues, 0, 5)),
            'issues_total' => count($issues),
            'received' => $connected === [] ? null : $this->summary($days)['received'],
        ];
    }

    /**
     * What one project received through each channel in the period: leads by provider, over the same window as the header. A project of
     * another workspace is not found (the model is tenant-scoped), so nothing of it is ever counted.
     *
     * @return array{project_id:string,days:int,total:int,by_channel:array<string,int>}
     */
    public function projectIntake(string $projectUuid, int $days = 30): array
    {
        $project = Project::query()->where('uuid', $projectUuid)->firstOrFail();
        $rows = Lead::query()->reorder()->where('project_id', $project->id)->where('created_at', '>=', now()->subDays($days))
            ->whereNotNull('provider')->selectRaw('provider, count(*) as n')->groupBy('provider')->toBase()->get();
        $by = [];
        foreach ($rows as $r) {
            $by[$this->value($r->provider)] = (int) $r->n;
        }

        return ['project_id' => $project->uuid, 'days' => $days, 'total' => array_sum($by), 'by_channel' => $by];
    }

    /**
     * Every channel as one card.
     *
     * @return array<int,array<string,mixed>>
     */
    public function channels(): array
    {
        [$failed, $latest] = $this->failureSummary();
        $integrations = Integration::query()->get()->keyBy(fn (Integration $i) => $this->value($i->provider));
        $rows = collect($this->health->all())->keyBy('key');

        $accounts = AdConnection::query()->get()->mapWithKeys(fn (AdConnection $c) => [(string) $c->platform => count((array) ($c->config['account_ids'] ?? []))]);

        // Which of the scopes the approval asked for the person did not grant; null where the platform never said (never guessed).
        $oauth = app(AdOAuth::class);
        $missing = AdConnection::query()->get()->mapWithKeys(function (AdConnection $c) use ($oauth) {
            $granted = $c->config['granted_scopes'] ?? null;

            return [(string) $c->platform => is_array($granted) ? array_values(array_diff($oauth->requiredScopes((string) $c->platform), $granted)) : null];
        });

        // The last real read of every source that pulls or is pushed to, defined once by the sync board.
        $sync = collect(app(SyncHealthBoard::class)->build()['sources'])->keyBy('provider');

        $cards = [];

        foreach ($rows as $key => $row) {
            // GitHub is a development feed, not a channel of customers.
            if ($key === 'github') {
                continue;
            }

            $integration = $integrations->get($key);

            // What the last real sends say, read here and only for the board: the plain health report does not pay for it.
            if (in_array($key, ['whatsapp', 'email'], true)) {
                $row['send'] = app(ChannelHealth::class)->read($key);
            }

            $card = $this->card($key, $row, $integration, (int) ($failed[$key] ?? 0), $sync->get($key));
            $card['linked_accounts'] = $accounts->has($key) ? (int) $accounts->get($key) : null;   // null = not an ad connection
            $card['missing_scopes'] = $missing->get($key);
            $cards[] = $this->withFix($card, $latest[$key] ?? null);
        }

        $cards[] = $this->withFix($this->landingForms((int) ($failed['landing_form'] ?? 0)), $latest['landing_form'] ?? null);

        if (WebhookSubscription::query()->exists() || ($failed['webhook_out'] ?? 0) > 0) {
            $cards[] = $this->withFix($this->outboundWebhooks((int) ($failed['webhook_out'] ?? 0)), $latest['webhook_out'] ?? null);
        }

        return $cards;
    }

    /** @return array<string,mixed> */
    private function card(string $key, array $row, ?Integration $integration, int $failed, ?array $sync = null): array
    {
        $pullable = ($row['flow'] ?? null) === 'pull' && $integration !== null && $key !== 'google_sheets';
        $truth = $this->truth->read($key, $row, $integration, $failed, $pullable);
        $syncTruth = $this->syncTruth($sync);

        // Connected on paper but not read for a long time is not "connected": the board says failing and what to press.
        if ($truth['status'] === 'connected' && ($syncTruth['reason'] ?? null) === 'read_late') {
            $truth['status'] = 'failing';
            $truth['action'] = $pullable ? 'retry' : $truth['action'];
        }
        $hasError = filled($row['last_error'] ?? null);

        $tone = match ($truth['status']) {
            'reconnect', 'backing_off', 'failing' => 'error',
            'paused' => 'paused',
            'idle', 'awaiting_credentials' => 'idle',
            'expiring' => 'warn',
            default => in_array($row['state'] ?? null, [IntegrationState::LIVE_VERIFIED, IntegrationState::PRODUCTION_VERIFIED], true) ? 'ok' : 'warn',
        };

        return [
            'key' => $key,
            'kind' => $row['kind'] ?? 'lead_source',
            'tone' => $tone,
            'state' => $row['state'] ?? null,
            'status' => $truth['status'],
            'last_sync_at' => $row['last_sync_at'] ?? null,
            'last_event_at' => $row['last_event_at'] ?? null,
            'next_run_at' => $row['next_sync_at'] ?? null,
            'rows_in' => $this->in($key, $row),
            'rows_out' => $this->out($key),
            'failed' => $failed,
            'error' => $hasError ? mb_substr((string) $row['last_error'], 0, 200) : null,
            // Whose problem it is (credential, permission, timeout, server, provider, data), so a card's error is never a bare text.
            'error_category' => $hasError ? self::category((string) $row['last_error']) : null,
            'action' => $truth['action'],
            'can_pause' => $pullable && $integration !== null && $integration->is_active,
            'paused' => $truth['paused'],
            'integration_id' => $integration?->uuid,
            'expires_at' => $truth['expires_at'],
            'backing_off_until' => $truth['backing_off_until'],
            'oauth_available' => $truth['oauth_available'],
            'test_via' => $truth['test_via'],
            // The last real read and why it is not current, where the channel is read or pushed to; null for the rest.
            'sync' => $syncTruth,
            // Whether a customer's reply can come back at all; null where the channel is not a two-way one.
            'receive' => $key === 'email' ? $this->emailReceive() : null,
            // The one thing recommended for this channel, in the shape of a recommended action (signal, reason, action, who, sensitive),
            // so the approval flow can take it as it is. Null when nothing is wrong or nothing a person can do.
            'recommended' => $this->mayEditChannels() ? $this->recommended($key, $truth, $syncTruth) : null,
            // Set only while real sends are refused: why, whose move it is, and what is stopped because of it.
            'send_down' => $truth['send_down'] === null ? null : $truth['send_down'] + ['holds' => $this->holds($key)],
        ];
    }

    /** The recommended step is for whoever may act on it: the same permission the recommended-actions contract asks for a channel step. */
    private function mayEditChannels(): bool
    {
        $user = auth()->user();

        return $user !== null && Permissions::has($user, 'integrations.edit');
    }

    /**
     * @param  array<string,mixed>  $truth
     * @param  array<string,mixed>|null  $sync
     * @return array{signal_kind:string, signal_ref:string, action:string, reason:string, owner_role:?string, sensitive:bool}|null
     */
    private function recommended(string $key, array $truth, ?array $sync): ?array
    {
        // Approving again changes who can reach the account, so it waits for an admin or a manager; a retry only repeats a read.
        [$action, $reason, $sensitive] = match (true) {
            in_array($truth['status'], ['reconnect', 'expiring'], true) => ['reconnect_channel', $truth['status'] === 'expiring' ? 'grant_expiring' : 'grant_refused', true],
            $truth['send_down'] !== null => ['fix_channel', (string) $truth['send_down']['group'], false],
            in_array($truth['status'], ['failing', 'backing_off'], true) && ($truth['action'] === 'retry' || ($sync['reason'] ?? null) !== null) => ['retry_sync', (string) ($sync['reason'] ?? $truth['status']), false],
            default => [null, null, false],
        };

        if ($action === null) {
            return null;
        }

        // A refused platform mail login is the platform owner's; no workspace role is named for it.
        $owner = $action === 'fix_channel' && ($truth['send_down']['actor'] ?? null) === 'owner' ? null : 'admin';

        return ['signal_kind' => 'recommendation', 'signal_ref' => $key, 'action' => $action, 'reason' => $reason, 'owner_role' => $owner, 'sensitive' => $sensitive];
    }

    /**
     * The sync board's reading of one source, in the board's own words: when the last read that counted finished, why it is not
     * current (if it is not), whose move that is and what to press. Null for a channel the board does not know.
     *
     * @param  array<string,mixed>|null  $source
     * @return array{last_success_at:?string, last_attempt_at:?string, reason:?string, actor:?string, unresolved_rows:int, consecutive_failures:int}|null
     */
    private function syncTruth(?array $source): ?array
    {
        if ($source === null) {
            return null;
        }

        $reason = $source['delivery']['reason'] ?? null;
        // Whose move: a refused token or secret is the workspace admin's; a read that is merely late is the platform's workers.
        $actor = match ($reason) {
            null => null,
            'read_late' => 'owner',
            default => 'admin',
        };

        return [
            'last_success_at' => $source['last_success_at'],
            'last_attempt_at' => $source['last_attempt_at'],
            'reason' => $reason,
            'actor' => $actor,
            'unresolved_rows' => (int) $source['unresolved_rows'],
            'consecutive_failures' => (int) ($source['consecutive_failures'] ?? 0),
        ];
    }

    /**
     * Replies come back only if the workspace's own mailbox is read, or the platform has an inbound address to route them to. Without
     * either a reply lands where the product never looks, so "no replies" is a gap in the measure, not proof nobody answered.
     *
     * @return array{possible:bool, via:?string}
     */
    private function emailReceive(): array
    {
        $own = Integration::query()->whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])
            ->where('is_active', true)->get()->contains(fn (Integration $i) => Mailbox::usable($i));

        return match (true) {
            $own => ['possible' => true, 'via' => 'mailbox'],
            filled(config('services.email_inbound.domain')) => ['possible' => true, 'via' => 'inbound_domain'],
            default => ['possible' => false, 'via' => null],
        };
    }

    /**
     * What waits on a channel that cannot send: switched-on rules with a step for it, and (email) campaigns held back.
     * Counted, never listed here; the lists are the automation and campaign screens.
     *
     * @return array{rules:int, campaigns:int}
     */
    private function holds(string $channel): array
    {
        $needle = $channel === 'email' ? ['send_email'] : ['send_whatsapp', 'ask_qualification', 'request_appointment', 'start_nurture'];

        $rules = AutomationRule::query()->where('is_enabled', true)->get(['actions'])
            ->filter(fn ($r) => collect((array) $r->actions)->contains(fn ($a) => in_array($a['type'] ?? null, $needle, true)))->count();

        $campaigns = $channel === 'email'
            ? MessageCampaign::query()->where('status', 'scheduled')->get(['filters'])->filter(fn ($c) => isset(((array) $c->filters)['_held']))->count()
            : 0;

        return ['rules' => $rules, 'campaigns' => $campaigns];
    }

    private function in(string $key, array $row): ?int
    {
        $n = (int) ($row['events'] ?? 0);

        return $n > 0 || ($row['last_event_at'] ?? null) !== null ? $n : null;
    }

    /** What went out through the channel, only where the product sends something. */
    private function out(string $key): ?int
    {
        if (! in_array($key, ['whatsapp', 'email'], true)) {
            return null;
        }

        $n = LeadMessage::query()->where('channel', $key)->where('direction', MessageDirection::Outbound)->count();

        return $n > 0 ? $n : null;
    }

    /** @return array<string,mixed> */
    private function landingForms(int $failed): array
    {
        $count = LeadSourceEvent::query()->where('provider', IntegrationProvider::LandingForm->value)->count();
        $last = $count > 0 ? LeadSourceEvent::query()->where('provider', IntegrationProvider::LandingForm->value)->max('received_at') : null;

        return [
            'key' => 'landing_form', 'kind' => 'lead_source',
            'tone' => $failed > 0 ? 'error' : ($count > 0 ? 'ok' : 'idle'),
            'state' => null,
            'last_sync_at' => null,
            'last_event_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'next_run_at' => null,
            'rows_in' => $count > 0 ? $count : null,
            'rows_out' => null,
            'failed' => $failed,
            'error' => null,
            'action' => $count > 0 || $failed > 0 ? 'none' : 'connect',
            'can_pause' => false, 'paused' => false, 'integration_id' => null,
            'status' => $failed > 0 ? 'failing' : ($count > 0 ? 'connected' : 'idle'), 'expires_at' => null, 'backing_off_until' => null, 'oauth_available' => null, 'test_via' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function outboundWebhooks(int $failed): array
    {
        $sent = WebhookDelivery::query()->where('status', WebhookDelivery::SUCCEEDED)->count();
        $last = WebhookDelivery::query()->whereNotNull('delivered_at')->max('delivered_at');
        $stopped = WebhookSubscription::query()->whereNotNull('paused_at')->exists();

        return [
            'key' => 'webhook_out', 'kind' => 'outbound',
            'tone' => $failed > 0 || $stopped ? 'error' : ($sent > 0 ? 'ok' : 'warn'),
            'state' => null,
            'last_sync_at' => null,
            'last_event_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'next_run_at' => null,
            'rows_in' => null,
            'rows_out' => $sent > 0 ? $sent : null,
            'failed' => $failed,
            'error' => null,
            'action' => $failed > 0 ? 'retry' : 'none',
            'can_pause' => false, 'paused' => false, 'integration_id' => null,
            'status' => $failed > 0 || $stopped ? 'failing' : ($sent > 0 ? 'connected' : 'idle'), 'expires_at' => null, 'backing_off_until' => null, 'oauth_available' => null, 'test_via' => null,
        ];
    }

    /**
     * The failures per channel key, counted with the same rules the list uses, and the newest reason of each.
     *
     * @return array{0:array<string,int>,1:array<string,string>}
     */
    private function failureSummary(): array
    {
        $by = [];
        $latest = [];

        foreach ($this->failures() as $item) {
            $by[$item['channel']] = ($by[$item['channel']] ?? 0) + 1;
            // The list is newest first, so the first reason seen per channel is the latest one.
            $latest[$item['channel']] ??= (string) $item['reason'];
        }

        return [$by, $latest];
    }

    /**
     * A card that failed says why, in the channel's own words, and always has one thing to do.
     * A source we only listen to (a form, a webhook, a mailbox) cannot be retried from here: the sender posts again,
     * so the one action is to open what was turned away and its reason.
     *
     * @param  array<string,mixed>  $card
     * @return array<string,mixed>
     */
    private function withFix(array $card, ?string $latestReason): array
    {
        if ((int) $card['failed'] <= 0) {
            return $card;
        }

        if (blank($card['error'] ?? null) && filled($latestReason)) {
            $card['error'] = mb_substr($latestReason, 0, 200);
        }

        if (($card['action'] ?? 'none') === 'none') {
            $card['action'] = 'review';
        }

        return $card;
    }

    /**
     * What failed, newest first, each with a reason group and whether it can be tried again from here.
     *
     * @return array<int,array<string,mixed>>
     */
    public function failures(?string $channel = null): array
    {
        /** @var Collection<int,array<string,mixed>> $items */
        $items = collect();

        // Rows a pull could not take in: one item per source, with how many rows are stuck.
        $integrations = Integration::query()->get()->keyBy('id');
        PullFailure::query()->orderByDesc('last_failed_at')->limit(500)->get()
            ->groupBy('integration_id')
            ->each(function (Collection $rows, $integrationId) use (&$items, $integrations) {
                $integration = $integrations->get($integrationId);

                if ($integration === null) {
                    return;
                }

                $newest = $rows->first();
                $items->push($this->item(
                    'pull:'.$integration->uuid, $this->value($integration->provider), 'pull', (string) $newest->error,
                    $newest->last_failed_at?->toIso8601String(), (int) $rows->sum('attempts'), true, $rows->count(),
                ));
            });

        // A source whose last call was refused, with no row to blame.
        foreach ($integrations as $integration) {
            $provider = $this->value($integration->provider);

            if (blank($integration->last_error) || in_array($provider, ['whatsapp', 'email', 'github', 'google_sheets', 'twilio_voice'], true)) {
                continue;
            }

            if ($items->contains(fn ($i) => $i['id'] === 'pull:'.$integration->uuid)) {
                continue;
            }

            $items->push($this->item(
                'integration:'.$integration->uuid, $provider, 'call', (string) $integration->last_error,
                ($integration->last_synced_at ?? $integration->updated_at)?->toIso8601String(), (int) $integration->consecutive_failures, true,
            ));
        }

        // A sheet whose latest pass failed.
        $sources = SheetSource::query()->where('is_active', true)->get();
        // The latest pass of every sheet in one read, not one read per sheet.
        $latestRuns = SheetSyncRun::query()
            ->whereIn('id', SheetSyncRun::query()->whereIn('sheet_source_id', $sources->modelKeys())->selectRaw('max(id)')->groupBy('sheet_source_id'))
            ->get()->keyBy('sheet_source_id');

        foreach ($sources as $source) {
            $run = $latestRuns->get($source->id);

            if ($run !== null && $run->status === SheetSyncRun::FAILED) {
                $items->push($this->item(
                    'sheet:'.$source->uuid, 'google_sheets', 'sheet', (string) ($run->error ?: $source->last_error),
                    ($run->finished_at ?? $run->started_at)?->toIso8601String(), 1, true,
                ));
            }
        }

        // The product's own emails that could not be sent.
        EmailDelivery::query()->where('status', EmailDelivery::FAILED)->latest('id')->limit(self::PER_SOURCE)->get()
            ->each(fn (EmailDelivery $d) => $items->push($this->item(
                'email:'.$d->uuid, 'email', 'send', (string) $d->last_error,
                ($d->failed_at ?? $d->updated_at)?->toIso8601String(), (int) $d->attempts, true,
            )));

        // Messages to leads that failed: listed so they are seen, resent from the lead's own conversation.
        LeadMessage::query()->where('direction', MessageDirection::Outbound)->where('status', MessageStatus::Failed)
            ->whereIn('channel', ['whatsapp', 'email'])->latest('id')->limit(self::PER_SOURCE)->get()
            ->each(fn (LeadMessage $m) => $items->push($this->item(
                'message:'.$m->uuid, $this->value($m->channel), 'send', (string) ($m->failure_reason ?: $m->failure_code),
                $m->failed_at?->toIso8601String(), (int) $m->attempts, false,
            )));

        // Outbound events a subscriber's server refused.
        WebhookDelivery::query()->where('status', WebhookDelivery::FAILED)->latest('id')->limit(self::PER_SOURCE)->get()
            ->each(fn (WebhookDelivery $d) => $items->push($this->item(
                'webhook:'.$d->uuid, 'webhook_out', 'send', (string) $d->error,
                $d->updated_at?->toIso8601String(), (int) $d->attempts, true,
            )));

        // Inbound posts that were turned away: the sender has to post again, so there is nothing to retry here.
        WebhookLog::query()->whereIn('status', ['rejected', 'failed'])->latest('received_at')->limit(self::PER_SOURCE)->get()
            ->each(fn (WebhookLog $l) => $items->push($this->item(
                'log:'.$l->uuid, $this->logChannel((string) $l->provider), 'inbound', (string) ($l->error ?: 'HTTP '.$l->http_status),
                $l->received_at?->toIso8601String(), 1, false,
            )));

        if ($channel !== null && $channel !== '') {
            $items = $items->where('channel', $channel);
        }

        return $items->sortByDesc('at')->values()->all();
    }

    private function logChannel(string $provider): string
    {
        return in_array($provider, ['landing_form'], true) ? 'landing_form' : ($provider !== '' ? $provider : 'generic_webhook');
    }

    /** @return array<string,mixed> */
    private function item(string $id, string $channel, string $kind, string $error, ?string $at, int $attempts, bool $retryable, int $count = 1): array
    {
        return [
            'id' => $id,
            'channel' => $channel,
            'kind' => $kind,
            'group' => self::group($error),
            'category' => self::category($error),
            'reason' => mb_substr($error, 0, 240),
            'at' => $at,
            'attempts' => $attempts,
            'count' => $count,
            'retryable' => $retryable,
        ];
    }

    /**
     * The same reason, named the way the screen speaks of it: whose problem it is, so a failure is never just "failed".
     * credential (the token or key), permission (allowed to connect, not to read), timeout, provider (the platform refused or limited us),
     * server (our side or a 5xx), data (a row that could not be taken in), unknown.
     */
    public static function category(string $error): string
    {
        $e = mb_strtolower($error);

        return match (true) {
            (bool) preg_match('/\b403\b|permission|denied|scope|forbidden|not allowed|insufficient/', $e) => 'permission',
            (bool) preg_match('/\b401\b|token|expired|unauthor|invalid.*(credential|key|grant|secret)|oauth|reconnect|authenticat|revoked/', $e) => 'credential',
            (bool) preg_match('/timeout|timed out|could not resolve|unreachable|connection (reset|refused)|cURL error 28/i', $e) => 'timeout',
            (bool) preg_match('/\b5\d\d\b|internal|server error|exception|unavailable/', $e) => 'server',
            (bool) preg_match('/\b429\b|rate.?limit|too many|throttl|quota|\b4\d\d\b|api error|platform/', $e) => 'provider',
            (bool) preg_match('/phone|mapping|invalid|required|missing|duplicate|validation|column|format/', $e) => 'data',
            default => 'unknown',
        };
    }

    /** The reason, sorted into the few groups a person can act on. Never the payload. */
    public static function group(string $error): string
    {
        $e = mb_strtolower($error);

        return match (true) {
            (bool) preg_match('/\b(401|403)\b|token|expired|unauthor|permission|denied|invalid.*(credential|key|grant)|oauth|reconnect|authenticat/', $e) => 'auth',
            (bool) preg_match('/\b429\b|rate.?limit|too many|throttl|quota/', $e) => 'limit',
            (bool) preg_match('/timeout|timed out|could not resolve|connection|unreachable|\b5\d\d\b|temporar/', $e) => 'network',
            (bool) preg_match('/phone|mapping|invalid|required|missing|duplicate|validation|column|format/', $e) => 'data',
            default => 'other',
        };
    }

    /**
     * Try one failure again through the path its own screen uses.
     *
     * @return array{id:string,ok:bool,result:string}
     */
    public function retry(string $id, TenantContext $context): array
    {
        [$kind, $uuid] = array_pad(explode(':', $id, 3), 2, '');

        if (! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
        }

        switch ($kind) {
            case 'pull':
            case 'integration':
                $integration = Integration::query()->where('uuid', $uuid)->first();
                $tenant = $context->get();

                if ($integration === null || $tenant === null) {
                    return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
                }

                $result = app(LeadPuller::class)->pull($tenant, $integration->fresh());

                return ['id' => $id, 'ok' => $result['error'] === null, 'result' => $result['error'] === null ? 'done' : 'failed'];

            case 'sheet':
                $source = SheetSource::query()->where('uuid', $uuid)->first();

                if ($source === null) {
                    return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
                }

                SyncSheetSource::dispatch($source->id, 'manual');

                return ['id' => $id, 'ok' => true, 'result' => 'queued'];

            case 'email':
                $delivery = EmailDelivery::query()->where('uuid', $uuid)->first();

                if ($delivery === null) {
                    return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
                }

                if ($delivery->status !== EmailDelivery::FAILED) {
                    return ['id' => $id, 'ok' => false, 'result' => 'not_failed'];
                }

                app(EmailDeliveries::class)->retry($delivery);

                return ['id' => $id, 'ok' => true, 'result' => 'queued'];

            case 'webhook':
                $delivery = WebhookDelivery::query()->where('uuid', $uuid)->first();

                if ($delivery === null) {
                    return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
                }

                $delivery->forceFill(['status' => WebhookDelivery::PENDING, 'error' => null])->save();
                DeliverWebhook::dispatch($delivery->id);

                return ['id' => $id, 'ok' => true, 'result' => 'queued'];
        }

        // Messages to a lead and inbound posts are not retried from here.
        return ['id' => $id, 'ok' => false, 'result' => 'not_retryable'];
    }

    private function value(mixed $provider): string
    {
        return $provider instanceof \BackedEnum ? (string) $provider->value : (string) $provider;
    }
}
