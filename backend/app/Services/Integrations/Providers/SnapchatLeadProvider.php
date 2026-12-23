<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;

/**
 * Snapchat Lead Generation forms.
 *
 * Snapchat's Marketing API documents no call that lists leads: answers are delivered by a signed webhook per form
 * (see SnapchatLeadWebhookController). This provider therefore never pulls — an earlier version asked an endpoint that
 * does not exist — and only maps a delivered payload (`ad_squad_*`, `lead_id`, `phone_number`, `create_time` …).
 */
class SnapchatLeadProvider extends AbstractLeadProvider
{
    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::Snapchat;
    }

    /** The ad account the forms belong to; the signing secrets are kept per form beside it. */
    public function requiredCredentials(): array
    {
        return ['ad_account_id'];
    }
}
