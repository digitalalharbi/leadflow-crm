<?php

namespace App\Domain\Tracking\Forms;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Leads\LeadTags;
use App\Domain\Tracking\Attribution;
use App\Domain\Tracking\ClickIds;
use App\Domain\Tracking\EventRecorder;
use App\Domain\Tracking\EventType;
use App\Domain\Tracking\Sessions;
use App\Domain\Tracking\Visitor;
use App\Enums\IntegrationProvider;
use App\Events\LeadSignal;
use App\Jobs\MirrorLeadToSheet;
use App\Models\LandingFormVersion;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Services\Leads\LeadIngestionService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What happens when somebody presses the button.
 *
 *   validate → ingest (normalise, de-duplicate, attribute, project, assign, automation — the one pipeline every
 *   lead takes) → record the submit with the id the browser's pixel shared → answer
 *
 * One submit is one event and one lead whatever the network does: a retry carries the same submission id and is
 * recognised, the same customer filling the form twice is one lead, and a refused answer makes nothing at all.
 * Nothing the visitor sends can choose what the server decides — the project, the source, the hidden fields.
 */
class LandingSubmission
{
    private const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    public function __construct(
        private FormSchema $schema,
        private Sessions $sessions,
        private EventRecorder $events,
        private LeadIngestionService $ingestion,
        private FormSignals $signals,
        private TenantContext $context,
        private LeadTags $tags,
    ) {}

    /**
     * @param  array<string,mixed>  $in  the validated body
     * @param  array{ip?:?string, user_agent?:?string, referer?:?string, external?:?string}  $request
     * @return array{status:int, body:array<string,mixed>}
     */
    public function handle(TrackingLink $link, LandingFormVersion $version, Tenant $tenant, array $in, array $request): array
    {
        // What was live when the visitor opened the page is what they are held to: the version, never the draft.
        $def = $version->snapshot;

        return $this->context->withTenant($tenant, function () use ($link, $version, $def, $tenant, $in, $request) {
            $visitor = Visitor::clean($in['visitor_id'] ?? null) ?? Visitor::newId();
            $agent = Visitor::agent($request['user_agent'] ?? null);
            $ids = ['tracking_link_id' => $link->id, 'visitor_id' => $visitor, 'project_id' => $link->project_id ?? $version->form->project_id, 'property_id' => $link->property_id,
                'campaign_id' => $link->campaign_id, 'platform' => Attribution::platformOf($link->channel), 'form_version_id' => $version->id,
                'utm_source' => $link->utm_source, 'utm_medium' => $link->utm_medium, 'utm_campaign' => $link->utm_campaign, 'utm_content' => $link->utm_content, 'utm_term' => $link->utm_term,
                'ip_hash' => Visitor::ipHash($request['ip'] ?? null), 'url' => $in['url'] ?? null] + $agent;

            // A bot fills what a person cannot see. It is thanked and nothing is made — but it is counted, as what it is.
            if (filled($in['website'] ?? null)) {
                $this->journey(EventType::FormSubmitAttempt, $ids, null, $in);
                $this->journey(EventType::FormRejected, $ids, null, $in, ['reason' => 'spam']);

                return $this->ok($def, $in['submission_id'], duplicate: false);
            }

            // The same submission twice (a retry, a double tap) is the first one.
            if (TrackingEvent::where('event_type', EventType::FormSubmit->value)->where('event_id', $in['submission_id'])->exists()) {
                $this->journey(EventType::FormDuplicate, $ids, Sessions::clean($in['session_id'] ?? null), $in, ['reason' => 'same_submission'], once: true);

                return $this->ok($def, $in['submission_id'], duplicate: true, link: $link);
            }

            // Every press of the button is an attempt, whatever becomes of it. The session carries the visit's context from here on.
            $clickIds = ClickIds::from((array) ($in['click_ids'] ?? []));
            $utm = array_filter(array_intersect_key($in, array_flip(self::UTM_KEYS)));
            $session = $this->sessions->touch($visitor, $in['session_id'] ?? null, $link, [
                'click_ids' => $clickIds, 'utm' => $utm, 'landing_url' => $in['url'] ?? null, 'referrer' => $in['referrer'] ?? ($request['referer'] ?? null),
                'ip_hash' => Visitor::ipHash($request['ip'] ?? null), 'consent' => ($in['consent'] ?? false) === true ? 'granted' : 'denied',
            ] + $agent);
            $ids += ['click_id' => ClickIds::primary($clickIds), 'referrer' => $in['referrer'] ?? ($request['referer'] ?? null)];
            $this->journey(EventType::FormSubmitAttempt, $ids, $session->session_id, $in);

            if (($def['consent_required'] ?? true) && ($in['consent'] ?? false) !== true) {
                $this->journey(EventType::FormRejected, $ids, $session->session_id, $in, ['reason' => 'consent', 'fields' => ['consent']]);

                return ['status' => 422, 'body' => ['success' => false, 'message' => 'Consent is required.', 'errors' => ['consent' => 'required']]];
            }

            $fields = $this->schema->normalize($def['fields'] ?? []);
            $result = $this->schema->validateSubmission($fields, (array) ($in['answers'] ?? []), $this->context($link, $in), $def['layout'] ?? null, ['default_country' => $def['settings']['default_country'] ?? 'SA']);

            if ($result['errors'] !== []) {
                // Which fields refused — their keys, never what was typed in them: that is what the drop-off by field is made of.
                $this->journey(EventType::FormRejected, $ids, $session->session_id, $in, ['reason' => 'validation', 'fields' => $this->fieldKeys(array_keys($result['errors']))]);

                return ['status' => 422, 'body' => ['success' => false, 'message' => 'Some answers need attention.', 'errors' => $result['errors']]];
            }

            // Anyone can type someone's number into a public form. The same number on the same page is let through a few times an hour and no more:
            // a loop of submissions is how a person ends up being contacted again and again by a company they never asked.
            $phone = (string) ($this->schema->toLead($fields, $result['values'])['phone'] ?? '');

            if ($phone !== '' && ! $this->withinPhoneAllowance($link, $phone)) {
                $this->journey(EventType::FormRejected, $ids, $session->session_id, $in, ['reason' => 'rate_limit']);

                return ['status' => 429, 'body' => ['success' => false, 'message' => 'Too many attempts.', 'errors' => ['_form' => 'too_many']]];
            }

            $this->journey(EventType::FormValidated, $ids, $session->session_id, $in);

            $incoming = $this->incoming($link, $version, $def, $fields, $result, $in, $visitor, $session->session_id, $clickIds, $utm, $agent);

            try {
                $ingested = $this->ingestion->ingest($tenant, $incoming);
            } catch (\Throwable $e) {
                // The press stays attributed to its link and campaign even when the lead could not be made: the failure is on the trail, the
                // visitor's retry (same submission id) is let through, and the error is still raised so nobody is told it worked.
                $this->journey(EventType::FormRejected, $ids, $session->session_id, $in, ['reason' => 'error']);

                throw $e;
            }

            if (! $ingested->wasAccepted()) {
                $this->journey(EventType::FormRejected, $ids, $session->session_id, $in, ['reason' => 'ingestion']);

                return ['status' => 422, 'body' => ['success' => false, 'message' => 'We could not take these details.', 'errors' => ['_form' => 'rejected']]];
            }

            $lead = $ingested->lead;

            // Which version of the form this customer saw, on the source event as well as on the trail.
            // The lead exists and carries its link from here on. What follows is decoration and rules: if one of them fails the lead, its
            // source and the submit event are kept (and the failure logged), never lost to a 500 that makes the visitor send it again.
            try {
                LeadSourceEvent::where('lead_id', $lead->id)->where('provider_lead_id', $in['submission_id'])->update(['form_version_id' => $version->id]);
                $this->signals->apply($lead, (array) ($def['settings']['signals'] ?? []), $result['values']);
                $this->asPage($lead, $version, $def, $ingested->isDuplicate());
            } catch (\Throwable $e) {
                Log::warning('landing_after_capture_failed', ['lead' => $lead->id, 'error' => $e::class]);
            }

            $this->events->record(EventType::FormSubmit, [
                'tracking_link_id' => $link->id,
                'lead_id' => $lead->id,
                'visitor_id' => $visitor,
                'session_id' => $session->session_id,
                'event_id' => $in['submission_id'],
                'project_id' => $lead->project_id ?? $link->project_id,
                'property_id' => $link->property_id,
                'campaign_id' => $link->campaign_id,
                'platform' => Attribution::platformOf($link->channel),
                'consent' => $session->consent,
                'url' => $in['url'] ?? null,
                'referrer' => $in['referrer'] ?? ($request['referer'] ?? null),
                'click_id' => ClickIds::primary($clickIds),
                'ip_hash' => Visitor::ipHash($request['ip'] ?? null),
                'form_version_id' => $version->id,
                // What was chosen on a matrix is aggregated on the form's analytics: choices only, never a name or a number.
                'meta' => array_filter(['form' => $version->form->uuid, 'version' => $version->version, 'duplicate_customer' => $ingested->isDuplicate(), 'external_key' => $request['external'] ?? null, 'matrix' => $this->matrixChoices($fields, $result['values'])]),
            ] + $agent);

            // The server's word that this press became (or rejoined) a lead. One per submission; `duplicate_customer` says the person was already known.
            $this->journey(EventType::LeadAccepted, $ids, $session->session_id, $in, ['duplicate_customer' => $ingested->isDuplicate()], lead: $lead, once: true);

            return $this->ok($def, $in['submission_id'], duplicate: false, link: $link, projectUuid: Project::whereKey($version->form->project_id)->value('uuid'), version: $version);
        });
    }

    /**
     * One step of the press-of-the-button journey, on the trail. Never allowed to cost the visitor their submission: a journey that cannot be written is
     * logged and the lead is kept. Only the keys of fields and a reason go in `meta` — nothing a person typed.
     *
     * @param  array<string,mixed>  $ids
     * @param  array<string,mixed>  $meta
     */
    private function journey(EventType $type, array $ids, ?string $sessionId, array $in, array $meta = [], ?Lead $lead = null, bool $once = false): void
    {
        try {
            $this->events->record($type, $ids + [
                'session_id' => $sessionId,
                'lead_id' => $lead?->id,
                // One id per submission for the outcomes (a replay is the same outcome); an attempt or a validation failure is each its own.
                'dedupe_key' => $once ? $type->value.':'.($in['submission_id'] ?? '') : null,
                'meta' => array_filter(['submission' => $in['submission_id'] ?? null] + $meta, fn ($v) => $v !== null && $v !== []),
            ]);
        } catch (\Throwable $e) {
            Log::warning('landing_journey_failed', ['type' => $type->value, 'error' => $e::class]);
        }
    }

    private function withinPhoneAllowance(TrackingLink $link, string $phone): bool
    {
        $key = 'landing-phone:'.$link->id.':'.sha1($phone);
        $max = (int) config('integrations.landing.phone_per_hour', 5);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }

        RateLimiter::hit($key, 3600);

        return true;
    }

    /** @param  list<string|int>  $keys @return list<string> */
    private function fieldKeys(array $keys): array
    {
        return array_slice(array_values(array_filter(array_map(fn ($k) => preg_match('/^[a-z][a-z0-9_]{0,30}$/', (string) $k) ? (string) $k : null, $keys))), 0, 20);
    }

    /**
     * What the server knows about the visit, for the form's hidden fields: the link's own say, never the browser's.
     *
     * @return array<string,string>
     */
    /**
     * What a page adds to the lead: which page brought it (the first one keeps the credit), the page's tags, the signal a rule can
     * hang on, and the optional copy to a spreadsheet — queued, so Google being down never costs a lead.
     */
    private function asPage(Lead $lead, LandingFormVersion $version, array $def, bool $returning): void
    {
        if ($lead->landing_form_id === null) {
            $lead->forceFill(['landing_form_id' => $version->landing_form_id])->saveQuietly();
        }

        $page = $def['page'] ?? null;

        if ($page !== null) {
            foreach ((array) ($page['tags'] ?? []) as $tag) {
                $this->tags->add($lead, (string) $tag, null, ['by' => 'landing_page']);
            }

            // A row per person, not per submit: submission ids are the visitor's to choose.
            if (! $returning && ($page['mirror']['enabled'] ?? false) === true && filled($page['mirror']['spreadsheet_id'] ?? null)) {
                MirrorLeadToSheet::dispatch($lead->id, $lead->tenant_id, (string) $page['mirror']['spreadsheet_id'], $page['mirror']['tab'] ?? null);
            }
        }

        // Anyone can type someone's number into a public form, as often as they like. A rule hears it once a day, or it becomes a way
        // to make the company message that person again and again.
        if (Cache::add("form-submitted:{$lead->id}:{$version->landing_form_id}", 1, now()->addDay())) {
            LeadSignal::dispatch($lead->fresh() ?? $lead, 'lead.form_submitted', ['returning' => $returning]);
        }
    }

    private function context(TrackingLink $link, array $in): array
    {
        return array_filter([
            'source' => $link->utm_source ?: (in_array($link->channel, ['other', 'landing_page', 'qr'], true) ? null : $link->channel),
            'medium' => $link->utm_medium,
            'campaign' => $link->utm_campaign,
            'content' => $link->utm_content,
            'term' => $link->utm_term,
            'project' => $link->project_id ? Project::whereKey($link->project_id)->value('name') : null,
            'unit' => $link->property_id ? Property::whereKey($link->property_id)->value('code') : null,
            'link' => $link->name,
            'landing_url' => $in['url'] ?? null,
            'referrer' => $in['referrer'] ?? null,
        ], fn ($v) => filled($v));
    }

    /**
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $values
     * @param  array<string,string>  $clickIds
     * @param  array<string,string>  $utm
     * @param  array<string,?string>  $agent
     */
    private function incoming(TrackingLink $link, LandingFormVersion $version, array $def, array $fields, array $result, array $in, string $visitor, string $sessionId, array $clickIds, array $utm, array $agent): IncomingLead
    {
        $values = $result['values'];
        $lead = $this->schema->toLead($fields, $values);
        $tracking = $lead['tracking'];

        // A custom field holds text: a list of choices reads as the labels the visitor saw, a tick as yes or no.
        $lead['custom'] = $this->schema->customAsText($fields, $lead['custom']);

        $data = array_diff_key($lead, array_flip(['tracking', 'raw'])) + [
            // The platform is the ad's (Meta, TikTok…), not "a landing page": that is how the page was reached, not who sent the customer.
            'platform' => Attribution::platformOf($link->channel) ?? 'landing_page',
            // A page's own address carries no campaign, so the ad's link is the only place that names one.
            'source' => $tracking['source'] ?? $link->utm_source ?? ($utm['utm_source'] ?? null),
            'campaign_name' => $tracking['campaign'] ?? $link->utm_campaign ?? ($utm['utm_campaign'] ?? null),
            'utm_source' => $link->utm_source ?? ($utm['utm_source'] ?? null),
            'utm_medium' => $link->utm_medium ?? ($utm['utm_medium'] ?? null),
            'utm_campaign' => $link->utm_campaign ?? ($utm['utm_campaign'] ?? null),
            'utm_term' => $link->utm_term ?? ($utm['utm_term'] ?? null),
            'utm_content' => $link->utm_content ?? ($utm['utm_content'] ?? null),
            'project_id' => $link->project_id ?? $version->form->project_id,
            'form_name' => $def['name'],
            'geo_source' => 'stated_form',
            'form_id' => $version->form->uuid,
            'form_version_id' => $version->id,
            'provider_lead_id' => $in['submission_id'],
            'click_id' => ClickIds::primary($clickIds),
            'visitor_id' => $visitor,
            'tracking_token' => $link->token,
            'referrer' => $in['referrer'] ?? null,
            'landing_url' => $in['url'] ?? null,
            'device' => $agent['device'] ?? null,
            'browser' => $agent['browser'] ?? null,
        ];

        // Every answer is kept as it came; the visit's own metadata beside it, never mixed into what the customer said.
        $raw = [
            'answers' => $lead['raw'],
            'tracking' => $tracking + array_filter(['session_id' => $sessionId, 'click_ids' => $clickIds, 'utm' => $utm]),
            // The phone as the visitor typed it, beside the one the lead keeps.
            'typed' => $result['raw'] ?? [],
            'form' => $version->form->uuid,
            'form_version' => $version->version,
            'submission_id' => $in['submission_id'],
        ];

        return IncomingLead::fromArray(IntegrationProvider::LandingForm, $data, $raw);
    }

    /**
     * The choices made on matrix fields, row by row — what to aggregate, nothing that identifies anybody.
     *
     * @param  list<array<string,mixed>>  $fields
     * @param  array<string,mixed>  $values
     * @return array<string,array<string,mixed>>
     */
    private function matrixChoices(array $fields, array $values): array
    {
        $out = [];

        foreach ($fields as $f) {
            if ($f['type'] === 'matrix' && isset($values[$f['key']])) {
                $out[$f['key']] = $values[$f['key']];
            }
        }

        return $out;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function ok(array $def, string $submissionId, bool $duplicate, ?TrackingLink $link = null, ?string $projectUuid = null, ?LandingFormVersion $version = null): array
    {
        $thanks = (array) ($def['settings']['thanks'] ?? []);

        return ['status' => 200, 'body' => ['success' => true, 'data' => [
            'ok' => true,
            'duplicate' => $duplicate,
            'event_id' => $submissionId,
            'thank_you' => [
                'title' => $def['thank_you_title'] ?? null, 'message' => $def['thank_you_message'] ?? null,
                'actions' => $thanks['actions'] ?? [],
                'redirect_url' => $thanks['redirect_url'] ?? null, 'redirect_delay' => $thanks['redirect_delay'] ?? 5,
            ],
            // What the page pushes to its dataLayer once — and only once — the lead is safely kept: the same id a browser pixel uses, so a
            // platform counts it once. Ids and names of campaigns; never a name, a number or an address of the customer.
            'datalayer' => array_filter([
                'event' => EventType::FormSubmit->canonical(),
                'event_id' => $submissionId,
                'project_id' => $projectUuid,
                'tracking_link_id' => $link?->uuid,
                'form_id' => $version?->form->uuid,
                'form_version' => $version?->version,
                'lead_stage' => 'new',
                'source' => $link?->utm_source,
                'medium' => $link?->utm_medium,
                'campaign' => $link?->utm_campaign,
            ]),
        ], 'message' => null, 'errors' => null]];
    }
}
