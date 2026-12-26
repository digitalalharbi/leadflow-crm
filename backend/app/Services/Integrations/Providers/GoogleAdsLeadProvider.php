<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;

/**
 * Google Ads Lead Form extensions. Google pushes to a configured webhook URL
 * with a shared `google_key`; we accept it through the generic webhook route
 * with this provider selected, so no polling is required.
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
}
