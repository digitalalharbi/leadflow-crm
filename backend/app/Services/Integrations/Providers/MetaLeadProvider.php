<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Facebook / Instagram Lead Ads. Meta delivers leads either via the Leadgen
 * webhook or by polling /{form_id}/leads; both arrive as a field_data array.
 */
class MetaLeadProvider extends AbstractLeadProvider
{
    private const SLACK_DAYS = 3;

    private const MAX_PAGES = 20;

    private const HISTORY_PAGES = 50;

    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::Meta;
    }

    public function requiredCredentials(): array
    {
        return ['access_token'];
    }

    /**
     * Meta's own field names. The {name, values[]} envelope is flattened by the
     * base provider, since those payloads also arrive at generic endpoints.
     */
    protected function aliases(): array
    {
        return parent::aliases() + [
            'full_name' => 'full_name',
            'phone_number' => 'phone',
            'email' => 'email',
            'city' => 'city',
            'street_address' => 'preferred_location',
        ];
    }

    public function pullsLeads(): bool
    {
        return true;
    }

    /**
     * One form when one is named; otherwise every form of every Page the approval covers, so an account connected by
     * approval has nothing to type. New enquiries also arrive by Meta's own notification; this catches what it missed.
     */
    public function fetch(Integration $integration): array
    {
        if (! $this->isConfigured($integration)) {
            return [];
        }

        $formId = Arr::get($integration->config, 'form_id');

        if ($formId) {
            return $this->formLeads($integration, (string) $formId, (string) $integration->credentials['access_token']);
        }

        $rows = [];

        foreach ((array) ($integration->credentials['page_tokens'] ?? []) as $pageId => $pageToken) {
            foreach ($this->forms((string) $pageId, (string) $pageToken) as $form) {
                foreach ($this->formLeads($integration, (string) $form['id'], (string) $pageToken) as $row) {
                    $rows[] = $row + ['form_id' => (string) $form['id'], 'form_name' => $form['name'] ?? null];
                }
            }
        }

        return $rows;
    }

    /** @return array<int, array{id:string, name?:string}> */
    private function forms(string $pageId, string $pageToken): array
    {
        return $this->pages("https://graph.facebook.com/v21.0/{$pageId}/leadgen_forms", ['fields' => 'id,name', 'limit' => 100], $pageToken, 3);
    }

    private function formLeads(Integration $integration, string $formId, string $token): array
    {
        /*
         * Once a form has been read, what arrived since (with days of slack, so a row that failed is offered again) is
         * followed page after page: a burst of more than a hundred is not cut off. A first read takes one page only;
         * older enquiries are brought in when somebody asks for the history.
         */
        $since = $integration->last_synced_at;
        $query = ['limit' => 100, 'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,platform,is_organic'];

        if ($since !== null) {
            $query['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since->copy()->subDays(self::SLACK_DAYS)->getTimestamp()]]);
        }

        return $this->pages("https://graph.facebook.com/v21.0/{$formId}/leads", $query, $token, match (true) {
            (bool) Arr::get($integration->config, 'all_history') => self::HISTORY_PAGES,
            $since === null => 1,
            default => self::MAX_PAGES,
        });
    }

    private function pages(string $url, array $query, string $token, int $limit): array
    {
        $rows = [];

        for ($page = 0; $page < $limit; $page++) {
            $response = Http::withToken($token)->timeout(30)->get($url, $query);

            if ($response->failed()) {
                throw new \RuntimeException('Meta Graph API error: '.$response->status());
            }

            array_push($rows, ...$response->json('data', []));
            $next = (string) $response->json('paging.next', '');

            // The token goes with the request, so only Meta's own address is followed.
            if (! str_starts_with($next, 'https://graph.facebook.com/')) {
                break;
            }

            $url = $next;
            $query = [];
        }

        return $rows;
    }
}
