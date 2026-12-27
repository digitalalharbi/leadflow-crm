<?php

namespace App\Services\Integrations\Providers;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\AttributionKeys;
use App\Domain\Tracking\PlatformCapabilities;
use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\RateLimited;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

abstract class AbstractLeadProvider implements LeadProviderInterface
{
    abstract public function provider(): IntegrationProvider;

    public function key(): string
    {
        return $this->provider()->value;
    }

    public function requiredCredentials(): array
    {
        return [];
    }

    public function isConfigured(?Integration $integration = null): bool
    {
        $required = $this->requiredCredentials();

        if ($required === []) {
            return true;
        }

        $credentials = $integration?->credentials ?? [];

        foreach ($required as $key) {
            if (blank(Arr::get($credentials, $key) ?? config("integrations.{$this->key()}.{$key}"))) {
                return false;
            }
        }

        return true;
    }

    public function fetch(Integration $integration): array
    {
        return [];
    }

    /** @var array{pages:int, partial?:string} what the last `fetch()` did, read by the puller for the sync history */
    protected array $stats = ['pages' => 0];

    /** @return array{pages:int, partial?:string} */
    public function lastStats(): array
    {
        return $this->stats;
    }

    /**
     * A refused call is an error that names its status (the puller reads 401 and 403 from it); a 429 is its own kind,
     * carrying how long the platform asked to wait, so the next attempt is not sooner than that.
     */
    protected function guard(Response $response, string $label): void
    {
        if ($response->status() === 429) {
            throw new RateLimited($label, (int) min(21_600, max(0, (int) $response->header('Retry-After'))));
        }

        if ($response->failed()) {
            // Meta answers a dead token and a throttled app with HTTP 400 and the reason in `error.code`.
            $code = (int) $response->json('error.code', 0);

            if (in_array($code, [4, 17, 32, 613, 80004], true)) {
                throw new RateLimited($label, 900);
            }

            throw new \RuntimeException($label.' error: '.(in_array($code, [102, 190], true) ? 401 : $response->status()));
        }
    }

    /**
     * The source refused us as a whole (credential, scope or rate), not one page or one form of it. Those end the read: more
     * pages would only repeat the refusal. Anything else that goes wrong part-way is a partial read.
     */
    protected function refusesWholeSource(\Throwable $e): bool
    {
        return $e instanceof RateLimited || preg_match('/\b(401|403|429)\b/', $e->getMessage()) === 1;
    }

    /**
     * What came back before a later page or form failed is kept and taken, and the failure is said out loud: the puller
     * then files the rows but does not move the "last read" time, so the part that failed is asked for again.
     */
    protected function markPartial(\Throwable|string $reason): void
    {
        $this->stats['partial'] = Str::limit($reason instanceof \Throwable ? $reason->getMessage() : $reason, 200);
    }

    /** How many pages a read may walk: the whole history on request, one page for a source never read, otherwise a generous cap. */
    protected function pageBudget(Integration $integration, int $normal = 20, int $history = 50): int
    {
        return match (true) {
            (bool) Arr::get($integration->config, 'all_history'), filled(Arr::get($integration->config, 'catchup_from')) => $history,
            $integration->last_synced_at === null => 1,
            default => $normal,
        };
    }

    /** Push by default: the source calls us, and there is nothing to poll. */
    public function pullsLeads(): bool
    {
        return false;
    }

    /** Provider-wide by default; a provider with an opt-in overrides it. */
    public function pullsLeadsFor(Integration $integration): bool
    {
        return $this->pullsLeads();
    }

    /**
     * Apply the tenant's field mapping, then the provider's own aliases.
     * Mapping is stored as { "incoming_key": "canonical_key" }.
     */
    protected function applyMapping(array $payload, ?Integration $integration): array
    {
        $flat = $this->flatten($payload);
        $mapped = [];

        $mapping = $integration?->field_mapping ?? [];

        foreach ($flat as $key => $value) {
            $canonical = $mapping[$key]
                ?? $mapping[strtolower($key)]
                ?? $this->aliases()[strtolower($key)]
                ?? (in_array($key, $this->canonicalKeys(), true) ? $key : null);

            if ($canonical !== null && ! isset($mapped[$canonical])) {
                $mapped[$canonical] = $value;
            }
        }

        // The source's own spelling of campaign, ad set, ad and form (`Campaign Name`, `ad-squad-id`, `campaignId`):
        // matched after folding, so a header's case or punctuation never costs the lead its campaign.
        foreach (AttributionKeys::extract($payload, (array) $mapping) as $field => $value) {
            if (in_array($field, ['campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name'], true) && blank($mapped[$field] ?? null)) {
                $mapped[$field] = $value;
            }
        }

        foreach ($integration?->defaults ?? [] as $key => $value) {
            if (! in_array($key, $this->defaultableKeys(), true)) {
                continue;
            }

            if (blank($mapped[$key] ?? null) && filled($value)) {
                $mapped[$key] = $value;
            }
        }

        return $mapped;
    }

    /**
     * Meta-style lead forms answer as a list of {name, values[]} rather than a
     * flat object. Understood by every provider, not just the Meta one, because
     * these payloads commonly arrive at a generic endpoint via Zapier or Make.
     */
    protected function normaliseAnswerList(array $payload): array
    {
        $answers = $payload['field_data'] ?? $payload['form_response'] ?? null;

        if (! is_array($answers)) {
            return $payload;
        }

        $flat = [];

        foreach ($answers as $field) {
            if (! is_array($field)) {
                continue;
            }

            $name = Arr::get($field, 'name') ?? Arr::get($field, 'key');
            $value = Arr::get($field, 'values.0') ?? Arr::get($field, 'value');

            if (is_string($name) && $value !== null && ! is_array($value)) {
                $flat[$name] = $value;
            }
        }

        if ($flat === []) {
            return $payload;
        }

        unset($payload['field_data'], $payload['form_response']);

        // In this envelope `id` is the provider's own lead id, which is what makes
        // a retried delivery traceable. Outside it, `id` is too generic to trust.
        foreach (['id', 'lead_id'] as $candidate) {
            if (filled($payload[$candidate] ?? null) && blank($payload['provider_lead_id'] ?? null)) {
                $payload['provider_lead_id'] = $payload[$candidate];
                break;
            }
        }

        // The envelope's own fields (campaign, ad, form) still apply; the answers
        // win where both carry the same key.
        return $flat + $payload;
    }

    /** Dot-flatten so nested provider payloads can be mapped with simple keys. */
    protected function flatten(array $payload): array
    {
        $flat = Arr::dot($payload);
        $result = [];

        foreach ($flat as $key => $value) {
            if (is_array($value)) {
                continue;
            }
            $result[$key] = $value;

            // Also expose the leaf of a nested key on its own ("lead.phone" =>
            // "phone"). A key with no dot has no leaf: taking one anyway would
            // let "xcity" pass itself off as "city".
            if (! str_contains($key, '.')) {
                continue;
            }

            $leaf = substr($key, strrpos($key, '.') + 1);

            if ($leaf !== '' && ! isset($result[$leaf])) {
                $result[$leaf] = $value;
            }
        }

        return $result;
    }

    /** Common inbound names seen across landing pages, sheets and ad platforms. */
    protected function aliases(): array
    {
        return [
            'name' => 'full_name',
            'fullname' => 'full_name',
            'full name' => 'full_name',
            'الاسم' => 'full_name',
            'client_name' => 'full_name',
            'customer_name' => 'full_name',
            'firstname' => 'first_name',
            'lastname' => 'last_name',
            'mobile' => 'phone',
            'mobile_number' => 'phone',
            'phone_number' => 'phone',
            'tel' => 'phone',
            'whatsapp' => 'phone',
            'الجوال' => 'phone',
            'رقم_الجوال' => 'phone',
            'email_address' => 'email',
            'mail' => 'email',
            'البريد' => 'email',
            'city_name' => 'city',
            'المدينة' => 'city',
            'campaign' => 'campaign_name',
            'campaign_title' => 'campaign_name',
            'adset' => 'adset_name',
            'ad_set_name' => 'adset_name',
            'ad' => 'ad_name',
            'creative_name' => 'ad_name',
            // Snapchat calls an ad set an ad squad and TikTok an ad group; they are the ad set.
            'ad_squad_id' => 'adset_id',
            'ad_squad_name' => 'adset_name',
            'adgroup_id' => 'adset_id',
            'adgroup_name' => 'adset_name',
            'ad_group_id' => 'adset_id',
            'ad_group_name' => 'adset_name',
            'campaignid' => 'campaign_id',
            'adid' => 'ad_id',
            'form' => 'form_name',
            /*
             * The source's own id for this row, which is the only thing that
             * survives us editing, merging or re-engaging the lead. Without it
             * a poll cannot tell a row it has already taken from a new one, so
             * every five-minute poll re-recorded the same leads as duplicates.
             *
             * `lead_id` and `leadgen_id` are named enough to trust; a bare `id`
             * is not, and is only read inside an answer envelope where it
             * unambiguously means the lead.
             */
            'lead_id' => 'provider_lead_id',
            'leadgen_id' => 'provider_lead_id',
            'external_id' => 'provider_lead_id',
            'budget' => 'budget_max',
            'utm_source' => 'source',
            'utm_campaign' => 'campaign_name',
        ];
    }

    /**
     * Fields an untrusted payload is allowed to set.
     *
     * Internal foreign keys (project_id, assigned_to) are deliberately absent:
     * they address global, sequential ids, so accepting them from a webhook body
     * would let one tenant point a lead at another tenant's row. Those are set
     * from tenant configuration instead, and re-resolved under the tenant scope
     * by LeadIngestionService.
     */
    protected function canonicalKeys(): array
    {
        return [
            'full_name', 'first_name', 'last_name', 'phone', 'email', 'city',
            'platform', 'source', 'campaign_name', 'campaign_id', 'adset_name',
            'adset_id', 'ad_name', 'ad_id', 'form_name', 'form_id',
            'provider_lead_id',
            'purchase_purpose', 'payment_method', 'preferred_property_type',
            'preferred_location', 'purchase_timeline', 'budget_min', 'budget_max',
            // What the customer wants, in real estate terms.
            'transaction_type', 'preferred_district', 'bedrooms', 'area_sqm', 'nationality', 'preferred_channel', 'reservation_intent',
        ];
    }

    /**
     * What a landing page's own script adds to a form post: who the visitor is, the link they came
     * through, and where they came from. Carried as-is — these are identifiers and context, never
     * something a payload is allowed to point at another workspace's rows with.
     */
    private const TRACKING_KEYS = [
        'visitor_id', 'mt_vid', 'tracking_token', 'mt_t', 'referrer', 'landing_url', 'device', 'browser',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'click_id', 'gclid', 'fbclid', 'ttclid', 'sccid',
    ];

    /** Fields an incoming payload may be mapped onto. */
    public function mappableKeys(): array
    {
        return $this->canonicalKeys();
    }

    /**
     * Keys a tenant may set through integration defaults. `project_id` and
     * `assigned_to` are allowed here — unlike in a payload mapping — because an
     * authenticated admin sets them, they are supplied as UUIDs, and they are
     * resolved under the tenant scope before being stored.
     */
    public function defaultableKeys(): array
    {
        return array_merge($this->canonicalKeys(), ['project_id', 'assigned_to']);
    }

    public function toIncomingLead(array $payload, ?Integration $integration = null): IncomingLead
    {
        $payload = $this->normaliseAnswerList($payload);

        $mapped = $this->applyMapping($payload, $integration);

        // Meta writes `fb` and `ig`; the product's own values are facebook and instagram, and an unknown spelling would
        // drop the lead out of every per-platform count and out of campaign linking.
        $mapped['platform'] = PlatformCapabilities::normalise($mapped['platform'] ?? null) ?: $this->provider()->defaultPlatform()->value;

        // `utm_source` and friends are aliased onto `source` and `campaign_name` above, which is right
        // for a human reading the lead and loses the UTM set; keep the originals too.
        foreach (self::TRACKING_KEYS as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key]) && ! isset($mapped[$key])) {
                $mapped[$key] = (string) $payload[$key];
            }
        }

        return IncomingLead::fromArray($this->provider(), $mapped, $payload);
    }
}
