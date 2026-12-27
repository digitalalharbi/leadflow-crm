<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\PullWindow;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/** TikTok Lead Generation instant forms. */
class TikTokLeadProvider extends AbstractLeadProvider
{
    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::TikTok;
    }

    public function requiredCredentials(): array
    {
        return ['access_token', 'advertiser_id'];
    }

    public function pullsLeads(): bool
    {
        return true;
    }

    /**
     * TikTok pages every list with `page` / `page_size` and says how many pages exist in `data.page_info.total_page`.
     * The lead endpoint's own contract could not be read from TikTok's portal here (BLOCKED_EXTERNAL), so the paging
     * is the Business API's common shape, and a reply without `page_info` is simply one page.
     */
    public function fetch(Integration $integration): array
    {
        $this->stats = ['pages' => 0];

        if (! $this->isConfigured($integration)) {
            return [];
        }

        $budget = $this->pageBudget($integration);
        $rows = [];

        for ($page = 1; $page <= $budget; $page++) {
            $response = Http::withHeaders([
                'Access-Token' => $integration->credentials['access_token'],
            ])->timeout(30)->get('https://business-api.tiktok.com/open_api/v1.3/pages/lead/task/', [
                'advertiser_id' => $integration->credentials['advertiser_id'],
                'page_id' => Arr::get($integration->config, 'page_id'),
                'page' => $page,
                'page_size' => 100,
            ]);

            if ($page > 1 && $response->failed() && ! in_array($response->status(), [401, 403, 429], true)) {
                $this->markPartial('TikTok Business API error: '.$response->status());

                break;
            }

            $this->guard($response, 'TikTok Business API');
            $this->stats['pages']++;

            // TikTok answers HTTP 200 for a refused call and puts the refusal in `code`, so `failed()` never
            // sees it: a revoked token used to read as "no new leads". 401xxx/4010x codes are authentication.
            $code = (int) $response->json('code', 0);

            if ($code !== 0) {
                $auth = in_array($code, [40100, 40101, 40102, 40103, 40104, 40105], true);

                if ($page > 1 && ! $auth) {
                    $this->markPartial('TikTok Business API error: code '.$code);

                    break;
                }

                throw new \RuntimeException('TikTok Business API error: '.($auth ? '401' : 'code '.$code));
            }

            array_push($rows, ...(array) $response->json('data.list', []));

            if ($page >= (int) $response->json('data.page_info.total_page', 1)) {
                break;
            }
        }

        return PullWindow::fresh($rows, PullWindow::since($integration));
    }
}
