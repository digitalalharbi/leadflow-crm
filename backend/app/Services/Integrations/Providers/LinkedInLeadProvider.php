<?php

namespace App\Services\Integrations\Providers;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\PullWindow;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * LinkedIn Lead Gen Forms through the Lead Sync API (`/rest/leadFormResponses`, finder `owner`).
 *
 * What the platform requires, from its documentation: the permission `r_marketing_leadgen_automation` (a separate
 * program; `r_ads` cannot read leads), a dated `LinkedIn-Version` header, the Rest.li 2.0 protocol header, URN values
 * in the query, and the member needing a role on the ad account and on the company page. LinkedIn also offers
 * `leadNotifications` webhooks (see LinkedInLeadNotificationController), which tell us a response id that `fetchOne` reads.
 * Polling stays as the safety net.
 *
 * An answer carries only a question id; the form definition says what each question is. When the definition cannot be
 * read, an answer is still recognised by its shape (an address with "@", a phone-like number) rather than dropped.
 */
class LinkedInLeadProvider extends AbstractLeadProvider
{
    private const API = 'https://api.linkedin.com/rest';

    private const PAGE = 100;

    private const MAX_PAGES = 20;

    /** predefinedField => the product's own field */
    private const FIELDS = [
        'FIRST_NAME' => 'first_name', 'LAST_NAME' => 'last_name', 'EMAIL' => 'email', 'PHONE_NUMBER' => 'phone',
        'CITY' => 'city', 'FULL_NAME' => 'full_name',
    ];

    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::LinkedIn;
    }

    public function requiredCredentials(): array
    {
        return ['access_token', 'account_id'];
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

        $http = $this->client((string) $integration->credentials['access_token']);
        $owner = '(sponsoredAccount:urn%3Ali%3AsponsoredAccount%3A'.rawurlencode((string) $integration->credentials['account_id']).')';
        // A little before the last pull so a late-arriving answer is not missed; what was taken is skipped by lead id.
        $catchUp = PullWindow::since($integration);
        $since = filled(data_get($integration->config, 'catchup_from')) && $catchUp !== null
            ? $catchUp->getTimestamp() * 1000
            : ($integration->last_synced_at && ! data_get($integration->config, 'all_history')
                ? ($integration->last_synced_at->getTimestamp() - 86400) * 1000
                : null);

        $rows = [];
        $forms = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $url = self::API.'/leadFormResponses?q=owner&owner='.$owner.'&leadType=(leadType:SPONSORED)&limitedToTestLeads=false'
                .($since ? '&submittedAtTimeRange=(start:'.$since.')' : '')
                .'&count='.self::PAGE.'&start='.($page * self::PAGE);
            $response = $http->get($url);

            if ($response->failed()) {
                // A later page that fails for its own reason keeps the pages already read and says so.
                if ($page > 0 && ! in_array($response->status(), [401, 403, 429], true)) {
                    $this->markPartial('LinkedIn API error: '.$response->status());

                    break;
                }

                // 401 / 403 read as "reconnect" upstream (no token, no scope, no role on the account or page); 429 is a timed wait.
                $this->guard($response, 'LinkedIn API');
            }

            $this->stats['pages']++;
            $elements = (array) $response->json('elements', []);

            foreach ($elements as $element) {
                if (is_array($element)) {
                    $rows[] = $this->row($element, $http, $forms);
                }
            }

            if (count($elements) < self::PAGE) {
                break;
            }
        }

        return $rows;
    }

    /**
     * One submission by id, for a `leadNotifications` delivery (which carries the response's id and nothing else).
     * Null when LinkedIn has no such response; a refusal throws, its status the exception code.
     */
    public function fetchOne(Integration $integration, string $responseId): ?array
    {
        if (! $this->isConfigured($integration)) {
            return null;
        }

        $http = $this->client((string) $integration->credentials['access_token']);
        $response = $http->get(self::API.'/leadFormResponses/'.rawurlencode($responseId));

        if ($response->status() === 404) {
            return null;
        }

        if ($response->failed()) {
            throw new \RuntimeException('LinkedIn API error: '.$response->status(), $response->status());
        }

        $element = (array) $response->json();
        $element['id'] ??= $responseId;
        $forms = [];

        return $this->row($element, $http, $forms);
    }

    private function client(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->timeout(30)->withHeaders([
            'LinkedIn-Version' => (string) config('integrations.linkedin.api_version'),
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    /** One submission, flattened to the fields the product reads. */
    private function row(array $element, PendingRequest $http, array &$forms): array
    {
        $formUrn = (string) ($element['versionedLeadGenFormUrn'] ?? '');
        $formId = preg_match('/leadGenForm:(\d+)/', $formUrn, $m) === 1 ? $m[1] : null;
        $questions = $formId === null ? [] : ($forms[$formId] ??= $this->questions($http, $formId));

        $row = [
            'lead_id' => (string) ($element['id'] ?? ''),
            'created_time' => $element['submittedAt'] ?? null,
            'form_id' => $formId,
        ];

        if (preg_match('/(\d+)\)?$/', (string) data_get($element, 'associatedEntity.associatedCreative', ''), $c) === 1) {
            $row['ad_id'] = $c[1];
        }

        foreach ((array) data_get($element, 'formResponse.answers', []) as $answer) {
            $value = $this->value($answer['answerDetails'] ?? null);

            if ($value === null) {
                continue;
            }

            $id = (string) ($answer['questionId'] ?? '');
            $field = $questions[$id]['field'] ?? null;
            $field ??= $this->guess($value, $row);
            $row[$field ?? ($id !== '' ? 'q_'.$id : 'answer_'.count($row))] = $value;
        }

        return array_filter($row, fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, array{field: ?string}> questionId => what it is */
    private function questions(PendingRequest $http, string $formId): array
    {
        try {
            $response = $http->get(self::API.'/leadForms/'.rawurlencode($formId));
        } catch (\Throwable) {
            return [];
        }

        if ($response->failed()) {
            return [];
        }

        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if (! is_array($node)) {
                return;
            }

            if (isset($node['questionId'])) {
                $found[(string) $node['questionId']] = ['field' => self::FIELDS[strtoupper((string) ($node['predefinedField'] ?? ''))] ?? null];
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($response->json());

        return $found;
    }

    private function value(mixed $details): ?string
    {
        if (is_string($details) && trim($details) !== '') {
            return trim($details);
        }

        if (! is_array($details)) {
            return null;
        }

        foreach (['answer', 'text', 'value'] as $key) {
            if (isset($details[$key]) && is_scalar($details[$key]) && trim((string) $details[$key]) !== '') {
                return trim((string) $details[$key]);
            }
        }

        foreach ($details as $child) {
            if (($found = $this->value($child)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Last resort when a question's meaning is unknown: what the value itself looks like. */
    private function guess(string $value, array $row): ?string
    {
        if (! isset($row['email']) && filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return 'email';
        }

        if (! isset($row['phone']) && preg_match('/^\+?[\d\s\-()٠-٩]{8,18}$/u', $value) === 1) {
            return 'phone';
        }

        return null;
    }
}
