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

    public function fetch(Integration $integration): array
    {
        if (! $this->isConfigured($integration)) {
            return [];
        }

        $formId = Arr::get($integration->config, 'form_id');

        if (! $formId) {
            return [];
        }

        $token = $integration->credentials['access_token'];
        $url = "https://graph.facebook.com/v21.0/{$formId}/leads";
        $query = ['limit' => 100];

        /*
         * Once a form has been read, what arrived since (with days of slack, so a row that failed is offered again) is
         * followed page after page: a burst of more than a hundred is not cut off. A first read takes one page only;
         * older enquiries are brought in when somebody asks for the history.
         */
        $since = $integration->last_synced_at;

        if ($since !== null) {
            $query['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since->copy()->subDays(self::SLACK_DAYS)->getTimestamp()]]);
        }

        $rows = [];
        $pages = match (true) {
            (bool) Arr::get($integration->config, 'all_history') => self::HISTORY_PAGES,
            $since === null => 1,
            default => self::MAX_PAGES,
        };

        for ($page = 0; $page < $pages; $page++) {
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
