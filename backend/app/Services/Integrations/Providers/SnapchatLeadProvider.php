<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\PullWindow;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Snapchat Lead Generation forms.
 *
 * What Snapchat documents: leads are delivered to a webhook (form id, lead id, `create_time` in milliseconds and the
 * answers), and list endpoints are paged with `limit` (50 to 1000) and a `paging.next_link` that carries the cursor.
 * It documents no endpoint that lists submitted leads, so the address read here is UNVERIFIED against a real account
 * (status: BLOCKED_EXTERNAL until one answers). Everything around it is built to be safe either way: the next page is
 * only ever followed on Snapchat's own host, rows older than the window since the last pull are dropped, and a 429
 * waits as long as Snapchat asked.
 */
class SnapchatLeadProvider extends AbstractLeadProvider
{
    private const HOST = 'https://adsapi.snapchat.com/';

    private const PAGE_SIZE = 200;

    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::Snapchat;
    }

    public function requiredCredentials(): array
    {
        return ['access_token', 'ad_account_id'];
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

        $accountId = $integration->credentials['ad_account_id'];
        $url = self::HOST."v1/adaccounts/{$accountId}/leads";
        $query = ['limit' => self::PAGE_SIZE];
        $budget = $this->pageBudget($integration);
        $rows = [];

        for ($page = 0; $page < $budget; $page++) {
            $response = Http::withToken($integration->credentials['access_token'])->timeout(30)->get($url, $query);
            $this->guard($response, 'Snapchat Marketing API');
            $this->stats['pages']++;

            foreach ((array) Arr::get($response->json() ?? [], 'leads', []) as $item) {
                // Snapchat wraps list items as {sub_request_status, <entity>}; a bare row is accepted too.
                $rows[] = is_array($item) && is_array($item['lead'] ?? null) ? $item['lead'] : $item;
            }

            $next = (string) $response->json('paging.next_link', '');

            // The token goes with the request, so only Snapchat's own address is followed.
            if (! str_starts_with($next, self::HOST)) {
                break;
            }

            $url = $next;
            $query = [];
        }

        return PullWindow::fresh($rows, PullWindow::since($integration));
    }
}
