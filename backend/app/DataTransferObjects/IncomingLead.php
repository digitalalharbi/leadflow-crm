<?php

namespace App\DataTransferObjects;

use App\Domain\Tracking\ClickIds;
use App\Enums\IntegrationProvider;
use Illuminate\Support\Arr;

/**
 * Provider-agnostic shape every lead source is translated into before it reaches
 * the ingestion service. Providers are responsible for producing this; the
 * ingestion service never sees a raw provider payload shape.
 */
class IncomingLead
{
    public function __construct(
        public readonly IntegrationProvider $provider,
        public readonly ?string $fullName = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
        public readonly ?string $city = null,
        public readonly ?string $platform = null,
        public readonly ?string $source = null,
        public readonly ?string $campaignName = null,
        public readonly ?string $campaignId = null,
        public readonly ?string $adsetName = null,
        public readonly ?string $adsetId = null,
        public readonly ?string $adName = null,
        public readonly ?string $adId = null,
        public readonly ?string $formName = null,
        public readonly ?string $formId = null,
        public readonly ?string $providerLeadId = null,
        /*
         * The platform's own id for the click. It is what lets a sale be
         * credited back to the ad that produced it — campaign and ad names tell
         * a human which campaign a lead came from and tell Meta nothing.
         */
        public readonly ?string $clickId = null,
        public readonly ?string $utmSource = null,
        public readonly ?string $utmMedium = null,
        public readonly ?string $utmCampaign = null,
        public readonly ?string $utmTerm = null,
        public readonly ?string $utmContent = null,
        public readonly ?int $projectId = null,
        public readonly ?int $assignedTo = null,
        public readonly ?string $purchasePurpose = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $preferredPropertyType = null,
        public readonly ?string $preferredLocation = null,
        public readonly ?string $purchaseTimeline = null,
        public readonly ?float $budgetMin = null,
        public readonly ?float $budgetMax = null,
        public readonly array $custom = [],
        /**
         * The real estate facts, keyed by lead column: transaction_type, preferred_district,
         * bedrooms, area_sqm, nationality, preferred_channel, reservation_intent. Kept as one
         * array because they are carried, not interpreted, between a form and the lead.
         *
         * @var array<string,mixed>
         */
        public readonly array $realEstate = [],
        /** The identity a landing page handed the visitor, and the link they came through. */
        public readonly ?string $visitorId = null,
        public readonly ?string $trackingToken = null,
        public readonly ?string $referrer = null,
        public readonly ?string $landingUrl = null,
        public readonly ?string $device = null,
        public readonly ?string $browser = null,
        public readonly array $rawPayload = [],
        /** What each custom key was called where it came from — a header, a form question. */
        public readonly array $customLabels = [],
        /** The frozen version of our own form the customer saw (landing_form_versions.id); null for any other source. */
        public readonly ?int $formVersionId = null,
        /** The product the customer asked about, exactly as the form or the source named it; null when nobody said. */
        public readonly ?string $productId = null,
        /** The country (a code or a name) and region the source or the customer gave; the phone's prefix is only a fallback (LeadCountry). */
        public readonly ?string $country = null,
        public readonly ?string $region = null,
        /** Who said it: stated_form | stated_source | stated_customer. */
        public readonly string $geoSource = 'stated_source',
    ) {}

    /**
     * Build from an already-mapped associative array (webhook + CSV + sheets all
     * run their field mapping first, then land here).
     */
    /** Version of the stored raw record's shape (`leads.payload_schema`); raise it only when that shape changes. */
    public const PAYLOAD_SCHEMA = 1;

    /** The same lead with a platform form's mapping applied: what it already knows stands, unless the map names that answer. */
    public function withMapping(?int $projectId, array $fields, array $custom): self
    {
        $names = ['full_name' => 'fullName', 'first_name' => 'firstName', 'last_name' => 'lastName', 'phone' => 'phone', 'email' => 'email', 'city' => 'city', 'product_id' => 'productId', 'country' => 'country', 'region' => 'region', 'budget_min' => 'budgetMin', 'budget_max' => 'budgetMax',
            'purchase_purpose' => 'purchasePurpose', 'payment_method' => 'paymentMethod', 'preferred_property_type' => 'preferredPropertyType', 'preferred_location' => 'preferredLocation', 'purchase_timeline' => 'purchaseTimeline'];
        $vars = get_object_vars($this);
        $vars['projectId'] = $projectId;
        $vars['custom'] = $custom + (array) ($this->custom ?? []);

        foreach ($fields as $key => $value) {
            // A budget is a number or it is nothing: a platform's "half a million" must not cost the lead.
            if (in_array($key, ['budget_min', 'budget_max'], true)) {
                $value = is_numeric(str_replace([',', ' '], '', (string) $value)) ? (float) str_replace([',', ' '], '', (string) $value) : null;
            }

            if (isset($names[$key]) && $value !== null) {
                $vars[$names[$key]] = $value;
            }
        }

        return new self(...$vars);
    }

    public static function fromArray(IntegrationProvider $provider, array $data, array $raw = []): self
    {
        $first = Arr::get($data, 'first_name');
        $last = Arr::get($data, 'last_name');
        $full = Arr::get($data, 'full_name') ?: trim(($first ?? '').' '.($last ?? ''));

        if ($full === '' && $first === null && $last === null) {
            $full = null;
        }

        // Split a single full name so the UI always has something for both columns.
        if ($first === null && $full) {
            $parts = preg_split('/\s+/', trim($full), 2);
            $first = $parts[0] ?? null;
            $last = $parts[1] ?? null;
        }

        return new self(
            provider: $provider,
            fullName: $full ?: null,
            firstName: $first,
            lastName: $last,
            phone: Arr::get($data, 'phone'),
            email: Arr::get($data, 'email'),
            city: Arr::get($data, 'city'),
            productId: filled($p = Arr::get($data, 'product_id')) && is_scalar($p) ? mb_substr(trim((string) $p), 0, 120) : null,
            platform: Arr::get($data, 'platform') ?: $provider->defaultPlatform()->value,
            source: Arr::get($data, 'source'),
            campaignName: Arr::get($data, 'campaign_name'),
            campaignId: Arr::get($data, 'campaign_id'),
            adsetName: Arr::get($data, 'adset_name'),
            adsetId: Arr::get($data, 'adset_id'),
            adName: Arr::get($data, 'ad_name'),
            adId: Arr::get($data, 'ad_id'),
            formName: Arr::get($data, 'form_name'),
            formId: Arr::get($data, 'form_id'),
            formVersionId: is_numeric($v = Arr::get($data, 'form_version_id')) ? (int) $v : null,
            providerLeadId: Arr::get($data, 'provider_lead_id'),
            /*
             * Each platform names its click id differently, and a landing page
             * that forwards one usually forwards it under the platform's own
             * name and spelling. Accepting them all costs nothing and is the
             * difference between a sale that can be credited and one that cannot.
             */
            clickId: Arr::get($data, 'click_id') ?? ClickIds::primary(ClickIds::from($data + $raw)),
            utmSource: Arr::get($data, 'utm_source'),
            utmMedium: Arr::get($data, 'utm_medium'),
            utmCampaign: Arr::get($data, 'utm_campaign'),
            utmTerm: Arr::get($data, 'utm_term'),
            utmContent: Arr::get($data, 'utm_content'),
            projectId: Arr::get($data, 'project_id'),
            assignedTo: Arr::get($data, 'assigned_to'),
            purchasePurpose: Arr::get($data, 'purchase_purpose'),
            paymentMethod: Arr::get($data, 'payment_method'),
            preferredPropertyType: Arr::get($data, 'preferred_property_type'),
            preferredLocation: Arr::get($data, 'preferred_location'),
            purchaseTimeline: Arr::get($data, 'purchase_timeline'),
            budgetMin: is_numeric(Arr::get($data, 'budget_min')) ? (float) Arr::get($data, 'budget_min') : null,
            budgetMax: is_numeric(Arr::get($data, 'budget_max')) ? (float) Arr::get($data, 'budget_max') : null,
            custom: Arr::get($data, 'custom', []),
            realEstate: self::realEstateFacts($data),
            visitorId: Arr::get($data, 'visitor_id') ?? Arr::get($data, 'mt_vid'),
            trackingToken: Arr::get($data, 'tracking_token') ?? Arr::get($data, 'mt_t'),
            referrer: Arr::get($data, 'referrer'),
            landingUrl: Arr::get($data, 'landing_url'),
            device: Arr::get($data, 'device'),
            browser: Arr::get($data, 'browser'),
            rawPayload: $raw ?: $data,
            customLabels: Arr::get($data, 'custom_labels', []),
            country: Arr::get($data, 'country'),
            region: Arr::get($data, 'region'),
            geoSource: (string) (Arr::get($data, 'geo_source') ?: 'stated_source'),
        );
    }

    /** @return array<string,mixed> */
    private static function realEstateFacts(array $data): array
    {
        $facts = [];

        foreach (['transaction_type', 'preferred_district', 'nationality', 'preferred_channel'] as $key) {
            if (filled(Arr::get($data, $key))) {
                $facts[$key] = (string) Arr::get($data, $key);
            }
        }

        foreach (['bedrooms'] as $key) {
            if (is_numeric(Arr::get($data, $key))) {
                $facts[$key] = (int) Arr::get($data, $key);
            }
        }

        if (is_numeric(Arr::get($data, 'area_sqm'))) {
            $facts['area_sqm'] = (float) Arr::get($data, 'area_sqm');
        }

        if (Arr::has($data, 'reservation_intent')) {
            $facts['reservation_intent'] = filter_var(Arr::get($data, 'reservation_intent'), FILTER_VALIDATE_BOOLEAN);
        }

        return $facts;
    }

    public function hasIdentity(): bool
    {
        return filled($this->phone) || filled($this->email);
    }

    /**
     * The raw payload is kept for traceability, so anything credential-shaped a
     * landing page happened to include is masked before it is persisted.
     */
    public function redactedPayload(): array
    {
        return self::redact($this->rawPayload);
    }

    private static function redact(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match('/secret|token|password|authorization|api[_-]?key/i', $key)) {
                $payload[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $payload[$key] = self::redact($value);
            }
        }

        return $payload;
    }
}
