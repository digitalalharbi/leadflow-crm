<?php

namespace App\Services\Leads;

use App\DataTransferObjects\IncomingLead;
use App\DataTransferObjects\IngestionResult;
use App\Domain\Attribution\AttributionLedger;
use App\Domain\Campaigns\CampaignResolver;
use App\Domain\Contacts\ContactResolver;
use App\Domain\Intake\IntakeLedger;
use App\Domain\Leads\DuplicateMatcher;
use App\Domain\Leads\LeadCountry;
use App\Domain\LeadSources\LeadFormMappings;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Qualification\QualificationEngine;
use App\Domain\Tracking\Attribution;
use App\Domain\Tracking\AttributionKeys;
use App\Domain\Tracking\EventRecorder;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\IntakeEvent;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The single door every lead walks through — webhook, CSV, Google Sheets, Meta,
 * or a rep typing it by hand. Nothing writes to the leads table directly.
 *
 *   normalize -> validate -> duplicate check -> create/re-engage
 *   -> source event -> assignment -> activity -> notification
 */
class LeadIngestionService
{
    /** Fields a workspace can gain from its sources without anybody creating them. */
    private const MAX_AUTO_FIELDS = 150;

    public function __construct(
        private PhoneNormalizer $phones,
        private LeadScoringService $scoring,
        private LeadAssignmentService $assignment,
        private ActivityLogger $activities,
        private TenantContext $context,
        private DuplicateMatcher $duplicates,
        private CampaignResolver $campaigns,
    ) {}

    /**
     * `$historicalAt` is when an old enquiry was really made. Such a lead is filed quietly: dated then, owned by
     * nobody, announced to no rule, no webhook and no ad platform, and held out of every response clock.
     */
    public function ingest(Tenant $tenant, IncomingLead $incoming, ?CarbonInterface $historicalAt = null): IngestionResult
    {
        return $this->context->withTenant($tenant, function () use ($tenant, $incoming, $historicalAt) {
            // A platform's form tied to a project: its project and its answers, before anything else looks at the lead.
            $incoming = app(LeadFormMappings::class)->apply($incoming);
            $settings = $tenant->settings;
            $countryCode = $settings?->default_country_code ?? '966';

            $normalizedPhone = $this->phones->normalize($incoming->phone, $countryCode);

            $validation = $this->validate($incoming, $normalizedPhone);
            if ($validation !== null) {
                // Kept in the intake ledger: a rejection that leaves no row is a lead nobody can ask about.
                app(IntakeLedger::class)->safely(fn () => app(IntakeLedger::class)->record($incoming, IntakeEvent::REJECTED, null, $validation, $historicalAt));

                return IngestionResult::rejected($validation);
            }

            $result = DB::transaction(function () use ($tenant, $incoming, $normalizedPhone, $settings, $historicalAt) {
                // Phone alone missed the same person arriving from a second
                // platform with a different number on the form. See
                // DuplicateMatcher for why the order of signals matters.
                $existing = $this->duplicates->find($incoming, $normalizedPhone, $this->resolveProjectId($incoming->projectId));

                // The provider sent this same submission again: nothing new happened, so nothing changes and no rule fires.
                if ($existing && $normalizedPhone === $existing->phone_normalized && $this->duplicates->byProviderLeadId($incoming)?->is($existing)) {
                    return IngestionResult::reEngaged($existing, false);
                }

                // Somebody already here, asking long ago: kept on their trail, and nothing about them changes.
                if ($existing && $historicalAt) {
                    $this->recordSourceEvent($existing, $incoming, true, $historicalAt);

                    return IngestionResult::reEngaged($existing, false);
                }

                if ($existing) {
                    return $this->reEngage($existing, $incoming, $normalizedPhone);
                }

                return $this->create($tenant, $incoming, $normalizedPhone, $settings, $historicalAt);
            });

            $this->ledger($incoming, $result, $historicalAt);

            return $result;
        });
    }

    /**
     * What arrived goes in the intake ledger after the lead is safe: the same provider event again is the same row, and a
     * lead from a platform form that no project claims is listed as unmapped instead of vanishing into "no project".
     */
    private function ledger(IncomingLead $incoming, IngestionResult $result, ?CarbonInterface $historicalAt): void
    {
        $lead = $result->lead;
        $unmapped = $lead !== null && $lead->project_id === null && (filled($incoming->formId) || filled($incoming->campaignId));
        $outcome = match (true) {
            $unmapped => IntakeEvent::UNMAPPED,
            $result->isDuplicate() => IntakeEvent::RE_ENGAGED,
            default => IntakeEvent::ACCEPTED,
        };

        app(IntakeLedger::class)->safely(function () use ($incoming, $lead, $outcome, $unmapped, $historicalAt) {
            $sourceEventId = $lead ? LeadSourceEvent::query()->where('lead_id', $lead->id)->latest('id')->value('id') : null;

            return app(IntakeLedger::class)->record($incoming, $outcome, $lead, $unmapped ? 'no_project_mapping' : null, $historicalAt, $sourceEventId);
        });

        // Where it came from, from the evidence that is now on file. A history row, not a field: never overwrites a past answer.
        if ($lead !== null) {
            app(AttributionLedger::class)->refreshSafely($lead);
        }
    }

    /**
     * What ingesting this row would do, decided by the same phone normalisation, the same validation and the same duplicate matcher
     * as a real ingest, and written nowhere. The import preview is built on this, so the preview and the import cannot disagree.
     *
     * @return array{outcome:'new'|'duplicate'|'failed', reason:?string, key:?string}
     */
    public function classify(Tenant $tenant, IncomingLead $incoming): array
    {
        return $this->context->withTenant($tenant, function () use ($tenant, $incoming) {
            $phone = $this->phones->normalize($incoming->phone, $tenant->settings?->default_country_code ?? '966');
            $invalid = $this->validate($incoming, $phone);

            if ($invalid !== null) {
                $reason = match (true) {
                    str_starts_with($invalid, 'A lead needs at least') => 'no_contact',
                    str_starts_with($invalid, 'The phone number could not') => 'phone_invalid',
                    default => 'field_invalid',
                };

                return ['outcome' => 'failed', 'reason' => $reason, 'key' => null];
            }

            $key = $phone ?? ($incoming->email ? 'email:'.mb_strtolower(trim($incoming->email)) : null);
            $existing = $this->duplicates->find($incoming, $phone, $incoming->projectId);

            return ['outcome' => $existing ? 'duplicate' : 'new', 'reason' => null, 'key' => $key];
        });
    }

    private function validate(IncomingLead $incoming, ?string $normalizedPhone): ?string
    {
        if (! $incoming->hasIdentity()) {
            return 'A lead needs at least a phone number or an email address.';
        }

        if (filled($incoming->phone) && $normalizedPhone === null) {
            return 'The phone number could not be parsed into a valid format.';
        }

        $validator = Validator::make([
            'full_name' => $incoming->fullName,
            'email' => $incoming->email,
        ], [
            'full_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
        ]);

        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        return null;
    }

    /**
     * Put the lead on the trail it left, before any rule reads it. A failure here costs the
     * attribution, never the lead: a customer who filled in a form is a customer first.
     */
    private function attribute(Lead $lead, IncomingLead $incoming): void
    {
        if (blank($incoming->visitorId) && blank($incoming->trackingToken)) {
            return;
        }

        try {
            DB::transaction(fn () => app(Attribution::class)->attachLead($lead, $incoming, app(EventRecorder::class)->link($incoming->trackingToken)));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function create(Tenant $tenant, IncomingLead $incoming, ?string $phone, $settings, ?CarbonInterface $historicalAt = null): IngestionResult
    {
        $lead = new Lead([
            'first_name' => $incoming->firstName,
            'last_name' => $incoming->lastName,
            'full_name' => $incoming->fullName ?: ($phone ?? $incoming->email),
            'phone' => $incoming->phone,
            'phone_normalized' => $phone,
            'email' => $incoming->email,
            'city' => $incoming->city,
            'platform' => $incoming->platform,
            'source' => $incoming->source,
            'campaign_name' => $incoming->campaignName,
            'campaign_id' => $incoming->campaignId,
            'adset_name' => $incoming->adsetName,
            'adset_id' => $incoming->adsetId,
            'ad_name' => $incoming->adName,
            'ad_id' => $incoming->adId,
            // The provider's id of the video/image, only when the payload carried one: no back-filling, no guessing.
            'asset_external_id' => AttributionKeys::asset($incoming->rawPayload),
            'form_name' => $incoming->formName,
            'form_id' => $incoming->formId,
            'click_id' => $incoming->clickId,
            'utm_source' => $incoming->utmSource,
            'utm_medium' => $incoming->utmMedium,
            'utm_campaign' => $incoming->utmCampaign,
            'utm_term' => $incoming->utmTerm,
            'utm_content' => $incoming->utmContent,
            'status' => LeadStatus::New,
            // Resolved under the tenant scope: an id belonging to another tenant
            // simply is not there, so it lands as null instead of leaking.
            'project_id' => $this->resolveProjectId($incoming->projectId),
            'budget_min' => $incoming->budgetMin,
            'budget_max' => $incoming->budgetMax,
            'purchase_purpose' => $incoming->purchasePurpose,
            'payment_method' => $incoming->paymentMethod,
            'preferred_property_type' => $incoming->preferredPropertyType,
            'preferred_location' => $incoming->preferredLocation,
            'purchase_timeline' => $incoming->purchaseTimeline,
        ] + (LeadCountry::resolve($incoming->country, $incoming->geoSource, $phone, $incoming->region, $incoming->city) ?? []) + ['region' => $incoming->region] + $incoming->realEstate + [
            'provider' => $incoming->provider->value,
            'provider_lead_id' => $incoming->providerLeadId,
            'provider_payload' => $incoming->redactedPayload() ?: null,
            'payload_schema' => IncomingLead::PAYLOAD_SCHEMA,
            'product_id' => $incoming->productId,
        ]);

        if ($historicalAt) {
            $lead->forceFill(['created_at' => $historicalAt, 'history_imported_at' => now()]);
        }

        $lead->save();

        // The person behind it: one contact per number in the workspace, however many projects they ask about.
        app(ContactResolver::class)->attach($lead);

        /*
         * Scored after the row exists, by the same engine the qualification
         * screen uses. Scoring the DTO separately meant an inbound lead and the
         * same lead re-saved by a rep could disagree about its own temperature.
         */
        $this->scoring->apply($lead);
        $lead->qualification_status = $this->scoring->qualificationStatus($lead);
        $lead->saveQuietly();

        $this->recordSourceEvent($lead, $incoming, false, $historicalAt);

        if ($historicalAt) {
            $this->storeCustomFields($lead, $incoming);
            app(QualificationEngine::class)->apply($lead);
            $this->activities->log($lead, ActivityType::Created, null, null, ['provider' => $incoming->provider->value, 'history' => true]);
            $this->linkCampaign($lead);

            return IngestionResult::created($lead->refresh());
        }

        $this->attribute($lead, $incoming);
        $this->storeCustomFields($lead, $incoming);
        // Answers that arrived as custom fields count for the workspace's own rules too.
        app(QualificationEngine::class)->apply($lead);
        $this->activities->log($lead, ActivityType::Created, null, null, ['provider' => $incoming->provider->value]);

        // Explicit assignment from the payload wins; otherwise fall back to tenant policy.
        $assignee = $incoming->assignedTo
            ? $tenant->users()->whereKey($incoming->assignedTo)->first()
            // The lead goes too: a project with its own team takes its own leads.
            : $this->assignment->pickAssignee($tenant, $lead);

        if ($assignee) {
            $this->assignment->assign($lead, $assignee);
        } elseif (! $incoming->assignedTo) {
            // Nobody: the queue records why (manual workspace, nobody on the project, everyone full), not only that it is empty.
            $this->assignment->noteUnassigned($lead);
        }

        $lead->refresh();

        // Nobody owns it, so nobody was told by the assignment: the managers are.
        ImportantAlerts::newLeadWithoutAnOwner($lead);

        // Tie the lead to its campaign, ad set and ad. Never allowed to cost the
        // lead: in a savepoint, so a failure here rolls back only itself.
        $this->linkCampaign($lead);

        /*
         * Announced after the lead is saved and assigned, never before: a rule
         * that reads `is_assigned` must see the finished record, and a listener
         * that fails must not be able to roll back the lead itself.
         */
        LeadCreated::dispatch($lead, null, [
            'provider' => $incoming->provider->value,
            'platform' => (string) $incoming->platform,
        ]);

        return IngestionResult::created($lead);
    }

    private function linkCampaign(Lead $lead): void
    {
        try {
            DB::transaction(fn () => $this->campaigns->linkLead($lead));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * A known phone number coming back is a re-engagement, not a new record.
     * We keep the original lead, attach the new attribution as a source event,
     * and surface it to the rep instead of silently dropping it.
     */
    private function reEngage(Lead $lead, IncomingLead $incoming, ?string $phone): IngestionResult
    {
        /*
         * A deleted lead coming back is a restore, and it is recorded as one.
         *
         * Deletion is a deliberate act: somebody removed that record, and its
         * notes, owner and history went with it. Bringing all of that back
         * without saying so means the lead reappears in the list as though it
         * had never gone, and the person who deleted it is told only that "this
         * number already exists" — about a record they cannot see.
         */
        $restored = $lead->trashed();

        if ($restored) {
            $lead->restore();
        }

        // Backfill only what is missing — never overwrite data a rep has curated.
        $backfill = array_filter([
            'email' => $lead->email ?: $incoming->email,
            'city' => $lead->city ?: $incoming->city,
            'product_id' => $lead->product_id ?: $incoming->productId,
            'full_name' => $lead->full_name ?: $incoming->fullName,
            'project_id' => $lead->project_id ?: $this->resolveProjectId($incoming->projectId),
        ], fn ($v) => $v !== null);

        $lead->fill($backfill);
        // A country somebody stated replaces one the phone only hinted at; nothing replaces a stated one.
        $said = LeadCountry::resolve($incoming->country, $incoming->geoSource, $phone, $lead->region ?: $incoming->region, $lead->city);

        if ($said !== null && ($lead->country === null || ($lead->geo_source === LeadCountry::INFERRED && $said['geo_source'] !== LeadCountry::INFERRED))) {
            $lead->fill($said);
        }

        $lead->region = $lead->region ?: $incoming->region;
        // They came back today: an ordinary lead from here on.
        $lead->history_imported_at = null;
        $lead->re_engaged_count = $lead->re_engaged_count + 1;

        // A returning lead is worth attention again: reopen if it was closed-lost.
        if ($lead->status === LeadStatus::Lost) {
            $lead->status = LeadStatus::New;
            $lead->lost_at = null;
            $lead->lost_reason_id = null;
        }

        $lead->save();

        $this->recordSourceEvent($lead, $incoming, true);
        $this->activities->log($lead, ActivityType::ReEngaged, null, null, [
            'provider' => $incoming->provider->value,
            'campaign_name' => $incoming->campaignName,
            // On the lead's own timeline, so the resurrection is answerable
            // later: it is the only place that records the record came back.
            'restored' => $restored,
        ]);

        LeadSignal::dispatch($lead, 'lead.re_engaged', ['provider' => $incoming->provider->value, 'restored' => $restored]);

        return IngestionResult::reEngaged($lead->refresh(), $restored);
    }

    /** Scoped lookup — a foreign or unknown project id resolves to null. */
    private function resolveProjectId(?int $projectId): ?int
    {
        if ($projectId === null) {
            return null;
        }

        return Project::whereKey($projectId)->value('id');
    }

    private function recordSourceEvent(Lead $lead, IncomingLead $incoming, bool $duplicate, ?CarbonInterface $at = null): void
    {
        LeadSourceEvent::create([
            'lead_id' => $lead->id,
            'provider' => $incoming->provider->value,
            'platform' => $incoming->platform,
            'source' => $incoming->source,
            'campaign_name' => $incoming->campaignName,
            'campaign_id' => $incoming->campaignId,
            'adset_name' => $incoming->adsetName,
            'ad_name' => $incoming->adName,
            'form_name' => $incoming->formName,
            'provider_lead_id' => $incoming->providerLeadId,
            'was_duplicate' => $duplicate,
            'payload' => $incoming->redactedPayload() ?: null,
            'received_at' => $at ?? now(),
        ]);
    }

    private function storeCustomFields(Lead $lead, IncomingLead $incoming): void
    {
        if ($incoming->custom === []) {
            return;
        }

        $fields = CustomField::whereIn('key', array_keys($incoming->custom))
            ->get()
            ->keyBy('key');

        /*
         * An answer to a question we have never seen — a new column in the
         * sheet, a custom question on the form — becomes a field of its own,
         * named the way its source named it. Dropping it would lose the one
         * thing the customer told us that the form designer thought mattered.
         * Capped, so a sheet with a column per day cannot mint fields forever.
         */
        $missing = array_diff(array_keys($incoming->custom), $fields->keys()->all());

        if ($missing !== [] && $incoming->customLabels !== []) {
            $room = max(0, self::MAX_AUTO_FIELDS - CustomField::count());
            $order = (int) CustomField::max('sort_order');

            foreach (array_slice(array_values($missing), 0, $room) as $key) {
                if (! isset($incoming->customLabels[$key])) {
                    continue;
                }

                $fields[$key] = CustomField::create([
                    'key' => $key,
                    'label' => mb_substr((string) $incoming->customLabels[$key], 0, 120),
                    'type' => 'text',
                    'is_active' => true,
                    'is_required' => false,
                    'sort_order' => ++$order,
                ]);
            }
        }

        foreach ($incoming->custom as $key => $value) {
            // A field somebody switched off stays off: its answers are not wanted.
            if (! $fields->has($key) || ! $fields[$key]->is_active || $value === null || $value === '') {
                continue;
            }

            CustomFieldValue::updateOrCreate(
                ['custom_field_id' => $fields[$key]->id, 'lead_id' => $lead->id],
                [
                    'value' => (string) $value,
                    // Which question, from which form: what a form-quality reading needs, kept beside the answer.
                    'question' => mb_substr((string) ($incoming->customLabels[$key] ?? $fields[$key]->label), 0, 255),
                    'form_version_id' => $incoming->formVersionId,
                    'form_ref' => filled($incoming->formId) ? mb_substr((string) $incoming->formId, 0, 120) : null,
                ],
            );
        }
    }
}
