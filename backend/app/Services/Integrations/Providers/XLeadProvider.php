<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Support\OAuth1;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * X lead gen cards, read through the Ads API's leads export (docs.x.com › Ads API › Lead generation).
 *
 * What X offers, and what this does with it:
 *   - forms are listed with `GET accounts/:id/lead_forms`;
 *   - leads are not listed: an export job is created per form and time window
 *     (`POST ad-export/api/v1/exports`, `entity_type=leads`), polled, then downloaded. X documents no webhook;
 *   - exports are limited to account administrators, and every call is signed OAuth 1.0a with keys the workspace holds.
 *
 * A job takes time, so a pull never waits for one. Each round does one thing per form: a finished job is downloaded,
 * a running job is left alone, and with nothing pending a job is started for the window since the last one ended.
 * The state lives in the integration's config (`x_exports`, `x_cursor`). Windows never overlap, so nothing is read twice.
 *
 * The documentation does not give the exported rows' columns; rows are taken as the form's field keys (`FULL_NAME`,
 * `EMAIL`, `PHONE_NUMBER` …), which the shared aliases already understand.
 */
class XLeadProvider extends AbstractLeadProvider
{
    private const BASE = 'https://ads-api.x.com/12';

    /** First read of a form reaches this far back, and no export job ever covers more than one window of this length. */
    private const FIRST_WINDOW_DAYS = 30;

    /** Furthest back a history start may be asked for (the same limit a catch-up has). */
    private const MAX_HISTORY_DAYS = 730;

    private const DONE = ['completed', 'complete', 'success', 'succeeded', 'done', 'finished'];

    private const FAILED = ['failed', 'error', 'cancelled', 'canceled', 'expired'];

    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::X;
    }

    public function requiredCredentials(): array
    {
        return ['consumer_key', 'consumer_secret', 'access_token', 'access_token_secret', 'account_id'];
    }

    public function pullsLeads(): bool
    {
        return true;
    }

    public function fetch(Integration $integration): array
    {
        $this->stats = ['pages' => 0];

        if (! $this->isConfigured($integration)) {
            return [];
        }

        $account = rawurlencode((string) $integration->credentials['account_id']);
        $pending = (array) data_get($integration->config, 'x_exports', []);
        $cursor = (array) data_get($integration->config, 'x_cursor', []);
        $rows = [];
        $now = time();

        $forms = $this->forms($integration, $account);
        $read = $forms === [];
        $lastFailure = null;

        foreach ($forms as $form) {
            try {
                $this->exportForm($integration, $account, $form, $pending, $cursor, $rows, $now);
                $read = true;
            } catch (\Throwable $e) {
                // One form's export failing for its own reason leaves its job and cursor as they were: it is asked again.
                if ($this->refusesWholeSource($e)) {
                    throw $e;
                }

                $this->markPartial($e);
                $lastFailure = $e;
            }
        }

        // Every form failing is the source failing, not a partial read.
        if (! $read && $lastFailure !== null) {
            unset($this->stats['partial']);

            throw $lastFailure;
        }

        $this->remember($integration, $pending, $cursor);

        return $rows;
    }

    /**
     * @param  array<string,mixed>  $pending
     * @param  array<string,mixed>  $cursor
     * @param  array<int,mixed>  $rows
     */
    private function exportForm(Integration $integration, string $account, string $form, array &$pending, array &$cursor, array &$rows, int $now): void
    {
        if (isset($pending[$form])) {
            $job = $pending[$form];
            $state = strtolower((string) data_get($this->call($integration, 'GET', "/accounts/{$account}/ad-export/api/v1/exports/".rawurlencode((string) $job['id'])), 'data.status', ''));

            if (in_array($state, self::DONE, true)) {
                array_push($rows, ...$this->download($integration, $account, (string) $job['id'], $form));
                $cursor[$form] = (int) $job['end'];
                unset($pending[$form]);
            } elseif (in_array($state, self::FAILED, true)) {
                // Try the same window again next round.
                unset($pending[$form]);
            }

            return;
        }

        // `x_history_from` asks for older leads than the first 30 days: read forward in 30-day windows, one job per
        // round, each starting where the last ended, so nothing is read twice and no single job is enormous.
        $start = (int) ($cursor[$form] ?? $this->historyStart($integration, $now) ?? $now - self::FIRST_WINDOW_DAYS * 86400);
        $end = min($now, $start + self::FIRST_WINDOW_DAYS * 86400);
        $created = $this->call($integration, 'POST', "/accounts/{$account}/ad-export/api/v1/exports", [
            'entity_type' => 'leads', 'lead_form_id' => $form, 'start_epoch' => $start, 'end_epoch' => $end, 'response_format' => 'json',
        ]);

        if (filled($id = data_get($created, 'data.id', data_get($created, 'id')))) {
            $pending[$form] = ['id' => (string) $id, 'end' => $end];
        }
    }

    /** The history start a workspace asked for, never further back than two years and never in the future. */
    private function historyStart(Integration $integration, int $now): ?int
    {
        $from = data_get($integration->config, 'x_history_from');

        if (! is_string($from) || $from === '' || ($at = strtotime($from)) === false) {
            return null;
        }

        return min($now, max($at, $now - self::MAX_HISTORY_DAYS * 86400));
    }

    /** @return list<string> */
    private function forms(Integration $integration, string $account): array
    {
        $ids = [];
        $next = null;

        for ($page = 0; $page < 10; $page++) {
            $data = $this->call($integration, 'GET', "/accounts/{$account}/lead_forms", array_filter(['count' => 200, 'cursor' => $next]));
            array_push($ids, ...array_map(fn ($f) => (string) ($f['id'] ?? ''), array_filter((array) ($data['data'] ?? []), 'is_array')));
            $next = $data['next_cursor'] ?? null;

            if (! $next) {
                break;
            }
        }

        return array_values(array_filter($ids));
    }

    /** @return list<array<string,mixed>> */
    private function download(Integration $integration, string $account, string $job, string $form): array
    {
        $data = $this->call($integration, 'GET', "/accounts/{$account}/ad-export/api/v1/exports/".rawurlencode($job).'/download');
        $list = array_is_list($data) ? $data : (array) ($data['data'] ?? []);

        return array_values(array_map(fn ($row) => ['form_id' => $form] + $row, array_filter($list, 'is_array')));
    }

    /** One signed call. A refusal throws with the status only, which the puller reads as "reconnect" on 401/403. */
    private function call(Integration $integration, string $method, string $path, array $params = []): array
    {
        $url = self::BASE.$path;
        $c = $integration->credentials;
        $header = OAuth1::header($method, $url, array_map('strval', $params), (string) $c['consumer_key'], (string) $c['consumer_secret'], (string) $c['access_token'], (string) $c['access_token_secret']);
        $request = Http::withHeaders(['Authorization' => $header])->acceptJson()->timeout(30);
        $response = $method === 'GET'
            ? $request->get($url.($params ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : ''))
            : $request->send($method, $url.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986));

        if ($response->failed()) {
            // 401 / 403 read as "reconnect"; 429 is a timed wait with the platform's own Retry-After.
            $this->guard($response, 'X Ads API');
        }

        return (array) ($response->json() ?? []);
    }

    /** Written straight to the row: the integration handed to a pull may be an unsaved copy holding borrowed keys. */
    private function remember(Integration $integration, array $pending, array $cursor): void
    {
        $config = array_merge((array) $integration->config, ['x_exports' => $pending, 'x_cursor' => $cursor]);

        DB::table('integrations')->where('id', $integration->id)->where('tenant_id', $integration->tenant_id)->update(['config' => json_encode($config)]);
    }
}
