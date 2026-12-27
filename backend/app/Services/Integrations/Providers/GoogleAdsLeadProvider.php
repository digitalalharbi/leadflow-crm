<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Google Ads Lead Form extensions. Google pushes to a configured webhook URL
 * with a shared `google_key`; we accept it through the generic webhook route
 * with this provider selected, so no polling is required.
 *
 * A workspace may also opt one integration in to being read (`config.pull_lead_forms`): Google then
 * answers a `lead_form_submission_data` query. Without the opt-in this stays push, so every existing
 * Google webhook is still a push source. Needs an approved developer token: AWAITING_CREDENTIALS.
 */
class GoogleAdsLeadProvider extends AbstractLeadProvider
{
    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::GoogleAds;
    }

    public function requiredCredentials(): array
    {
        return ['google_key'];
    }

    protected function aliases(): array
    {
        return parent::aliases() + [
            'lead_id' => 'provider_lead_id',
            'campaign_id' => 'campaign_id',
        ];
    }

    /** Google's standard column ids, as the product names them. */
    private const COLUMNS = [
        'FULL_NAME' => 'full_name', 'FIRST_NAME' => 'first_name', 'LAST_NAME' => 'last_name',
        'EMAIL' => 'email', 'PHONE_NUMBER' => 'phone', 'WORK_EMAIL' => 'email', 'WORK_PHONE' => 'phone',
        'CITY' => 'city',
    ];

    /**
     * A Google lead form delivers its answers as `user_column_data: [{column_id, column_name, string_value}]`, and the
     * click id (`gcl_id`) beside them. The old mapping sent the whole list to `full_name`, which flattening drops,
     * so a real delivery arrived with no name, no phone and no email. Standard columns become their own fields;
     * a custom question keeps its own name; the click id stays in the payload and never replaces the lead's source.
     */
    protected function normaliseAnswerList(array $payload): array
    {
        $columns = $payload['user_column_data'] ?? null;

        if (is_array($columns)) {
            unset($payload['user_column_data']);

            foreach ($columns as $column) {
                if (! is_array($column) || ! is_scalar($column['string_value'] ?? null) || trim((string) $column['string_value']) === '') {
                    continue;
                }

                $id = strtoupper((string) ($column['column_id'] ?? ''));
                $key = self::COLUMNS[$id] ?? ((string) ($column['column_name'] ?? '') ?: strtolower($id));

                if ($key !== '' && ! isset($payload[$key])) {
                    $payload[$key] = trim((string) $column['string_value']);
                }
            }
        }

        return parent::normaliseAnswerList($payload);
    }

    /** Push unless this integration opted in to being read. */
    public function pullsLeadsFor(Integration $integration): bool
    {
        return Arr::get($integration->config ?? [], 'pull_lead_forms') === true;
    }

    public function isConfigured(?Integration $integration = null): bool
    {
        if (! parent::isConfigured($integration)) {
            return false;
        }

        if ($integration === null || ! $this->pullsLeadsFor($integration)) {
            return true;
        }

        foreach (['access_token', 'developer_token', 'customer_id'] as $key) {
            if (blank(Arr::get($integration->credentials ?? [], $key))) {
                return false;
            }
        }

        return true;
    }

    public function fetch(Integration $integration): array
    {
        if (! $this->pullsLeadsFor($integration) || ! $this->isConfigured($integration)) {
            return [];
        }

        $customer = preg_replace('/\D/', '', (string) $integration->credentials['customer_id']);
        $since = $integration->last_synced_at && ! Arr::get($integration->config, 'all_history')
            ? $integration->last_synced_at->copy()->subDay()
            : null;
        $query = 'SELECT lead_form_submission_data.id, lead_form_submission_data.campaign, lead_form_submission_data.submission_date_time, '
            .'lead_form_submission_data.lead_form_submission_fields FROM lead_form_submission_data'
            .($since ? " WHERE lead_form_submission_data.submission_date_time >= '".$since->utc()->format('Y-m-d H:i:s')."'" : '')
            .' ORDER BY lead_form_submission_data.submission_date_time';

        $headers = ['developer-token' => (string) $integration->credentials['developer_token']];

        if (filled($login = Arr::get($integration->credentials, 'login_customer_id'))) {
            $headers['login-customer-id'] = preg_replace('/\D/', '', (string) $login);
        }

        $response = Http::withToken((string) $integration->credentials['access_token'])->withHeaders($headers)->acceptJson()->timeout(30)
            ->post('https://googleads.googleapis.com/'.Arr::get($integration->config, 'api_version', 'v20').'/customers/'.$customer.'/googleAds:search', ['query' => $query]);

        if ($response->failed()) {
            // 401 / 403 read as "reconnect" upstream: no token, no scope, or no approved developer token.
            throw new \RuntimeException('Google Ads API error: '.$response->status());
        }

        $this->stats = ['pages' => 1];
        $map = ['FULL_NAME' => 'full_name', 'FIRST_NAME' => 'first_name', 'LAST_NAME' => 'last_name', 'EMAIL' => 'email', 'WORK_EMAIL' => 'email',
            'PHONE_NUMBER' => 'phone', 'WORK_PHONE' => 'phone', 'CITY' => 'city'];

        return collect((array) $response->json('results', []))->map(function ($result) use ($map) {
            $data = (array) data_get($result, 'leadFormSubmissionData', []);
            $row = ['provider_lead_id' => $data['id'] ?? null, 'campaign_id' => preg_replace('/\D/', '', basename((string) ($data['campaign'] ?? ''))) ?: null];

            foreach ((array) ($data['leadFormSubmissionFields'] ?? []) as $field) {
                $key = $map[(string) ($field['fieldType'] ?? '')] ?? null;

                if ($key !== null && filled($field['fieldValue'] ?? null)) {
                    $row[$key] ??= (string) $field['fieldValue'];
                }
            }

            return array_filter($row, fn ($v) => $v !== null);
        })->values()->all();
    }
}
