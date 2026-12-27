<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\PullWindow;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Facebook / Instagram Lead Ads. Meta delivers leads either via the Leadgen
 * webhook or by polling /{form_id}/leads; both arrive as a field_data array.
 */
class MetaLeadProvider extends AbstractLeadProvider
{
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
        $this->stats = ['pages' => 0];

        if (! $this->isConfigured($integration)) {
            return [];
        }

        $formId = Arr::get($integration->config, 'form_id');

        if ($formId) {
            return $this->formLeads($integration, (string) $formId, (string) $integration->credentials['access_token']);
        }

        $rows = [];
        // Whether anything was read at all: every Page and form failing is the source failing, not a partial read.
        $read = false;
        $lastFailure = null;

        foreach ((array) ($integration->credentials['page_tokens'] ?? []) as $pageId => $pageToken) {
            try {
                $forms = $this->forms((string) $pageId, (string) $pageToken);
            } catch (\Throwable $e) {
                // One Page that fails for its own reason must not cost the leads of the others.
                if ($this->refusesWholeSource($e)) {
                    throw $e;
                }

                $this->markPartial($e);
                $lastFailure = $e;

                continue;
            }

            $read = $read || $forms === [];

            foreach ($forms as $form) {
                try {
                    $leads = $this->formLeads($integration, (string) $form['id'], (string) $pageToken);
                } catch (\Throwable $e) {
                    // A deleted or unreadable form is that form's problem: the others are still read, and the read is marked partial.
                    if ($this->refusesWholeSource($e)) {
                        throw $e;
                    }

                    $this->markPartial($e);
                    $lastFailure = $e;

                    continue;
                }

                $read = true;

                foreach ($leads as $row) {
                    $rows[] = $row + ['form_id' => (string) $form['id'], 'form_name' => $form['name'] ?? null];
                }
            }
        }

        if (! $read && $lastFailure !== null) {
            unset($this->stats['partial']);

            throw $lastFailure;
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
        $since = PullWindow::since($integration);
        $query = ['limit' => 100, 'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,platform,is_organic'];

        if ($since !== null) {
            $query['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since->getTimestamp()]]);
        }

        return $this->pages("https://graph.facebook.com/v21.0/{$formId}/leads", $query, $token, $this->pageBudget($integration, self::MAX_PAGES, self::HISTORY_PAGES));
    }

    private function pages(string $url, array $query, string $token, int $limit): array
    {
        $rows = [];

        for ($page = 0; $page < $limit; $page++) {
            $response = Http::withToken($token)->timeout(30)->get($url, $query);

            if ($page > 0 && $response->failed() && ! in_array($response->status(), [401, 403, 429], true) && ! in_array((int) $response->json('error.code', 0), [4, 17, 32, 102, 190, 613, 80004], true)) {
                $this->markPartial('Meta Graph API error: '.$response->status());

                break;
            }

            $this->guard($response, 'Meta Graph API');
            $this->stats['pages']++;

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
