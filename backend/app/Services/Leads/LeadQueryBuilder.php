<?php

namespace App\Services\Leads;

use App\Domain\Access\Permissions;
use App\Domain\Analytics\LeadBreakdown;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Automation\RuleMatcher;
use App\Domain\Campaigns\AdHierarchy;
use App\Domain\Insights\FindingLists;
use App\Domain\Integrations\NonAdSources;
use App\Domain\Leads\JourneyWindow;
use App\Domain\Leads\LeadClassification;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadTags;
use App\Domain\Leads\LeadViews;
use App\Domain\Sla\LateLeads;
use App\Domain\Tracking\EntryLevels;
use App\Domain\Tracking\Forms\FormAftercare;
use App\Domain\Tracking\Forms\FormAnswerAnalytics;
use App\Domain\Tracking\LeadOrigins;
use App\Enums\LeadStatus;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\AutomationRule;
use App\Models\Campaign;
use App\Models\ConversionExport;
use App\Models\CustomField;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\TrackingLink;
use App\Models\User;
use App\Support\Uuid;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shared filter/sort/search logic for the leads table, the pipeline board and
 * every report, so "the filters" mean the same thing everywhere.
 */
class LeadQueryBuilder
{
    private const SORTABLE = [
        'created_at', 'updated_at', 'full_name', 'score',
        'next_follow_up_at', 'last_contact_at', 'status',
    ];

    /** The most ids one `ids` filter reads. */
    public const MAX_IDS = 5000;

    public function __construct(private PhoneNormalizer $phones) {}

    public function build(Request $request, User $user): Builder
    {
        $query = Lead::query()->visibleTo($user);

        $this->applySearch($query, $request->string('search')->toString());
        $this->applyFilters($query, $request);
        $this->applyLocalDays($query, $request, $user);
        $this->applySort($query, $request);

        return $query;
    }

    /**
     * Public so the global search uses the same definition the leads list
     * does. Two places that both "search leads" and disagree about what a
     * phone number matches is the kind of thing somebody discovers while a
     * customer is on the line.
     */
    public function applySearch(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        /*
         * A term made of digits is a phone number, and nobody searching for one
         * wants it matched against names. Going straight to the normalised
         * column turns a three-column ILIKE scan into an index lookup on
         * (tenant_id, phone_normalized) — about 200ms to under 1ms at 10k rows,
         * and the gap widens with volume.
         */
        // Searching by a number or an address one may not read would spell it out one match at a time.
        $viewer = request()->user();
        $seesContacts = $viewer === null || Permissions::has($viewer, 'contacts.view');

        if ($this->looksLikePhone($term)) {
            if (! $seesContacts) {
                $query->whereRaw('1 = 0');

                return;
            }

            $normalized = $this->phones->normalize($term);
            // Via the normaliser, so ٠٥١٢٣٤٥٦٧٨ yields digits like 0512345678 does.
            $digits = $this->phones->digits($term);

            $query->where(function (Builder $q) use ($normalized, $digits) {
                if ($normalized) {
                    $q->where('phone_normalized', $normalized);
                }

                // Fallback for a partial number the rep half-remembers.
                $q->orWhere('phone', 'like', '%'.$digits.'%');
            });

            return;
        }

        $query->where(function (Builder $q) use ($term, $seesContacts) {
            $q->where('full_name', 'ilike', '%'.$term.'%')
                ->when($seesContacts, fn ($contact) => $contact->orWhere('email', 'ilike', '%'.$term.'%'));
        });
    }

    /**
     * A phone-shaped term: digits — Latin or Arabic-Indic — plus the punctuation
     * people type into a phone field, and no letters at all.
     */
    private function looksLikePhone(string $term): bool
    {
        if (preg_match('/\p{L}/u', $term)) {
            return false;
        }

        return strlen($this->phones->digits($term)) >= 4;
    }

    /** Only the known classifications reach the SQL, as bindings. */
    private function applyClassification(Builder $query, array $wanted): void
    {
        $keys = array_values(array_intersect($wanted, LeadClassification::values()));

        if ($keys === []) {
            $query->whereRaw('false');

            return;
        }

        $query->whereRaw('('.LeadClassification::sql('leads').') in ('.implode(', ', array_fill(0, count($keys), '?')).')', $keys);
    }

    /** Any of the tags asked for, without case: the chip says "VIP", the row may say "vip". */
    private function applyTags(Builder $query, array $wanted): void
    {
        $tags = array_slice(LeadTags::normalise($wanted), 0, 5);

        if ($tags === []) {
            return;
        }

        $query->where(function (Builder $q) use ($tags) {
            foreach ($tags as $tag) {
                $q->orWhereRaw(
                    'exists (select 1 from jsonb_array_elements_text(leads.tags) t where lower(t) = ?)',
                    [mb_strtolower($tag)],
                );
            }
        });
    }

    /**
     * Filter by what the workspace asks about its leads: `cf[<key>]=value`, one entry per custom field.
     *
     * What a value means follows the field's own type, read from this company's field definitions — so a key from
     * another company, or one that is switched off, matches nothing rather than everything. Text is "contains",
     * a choice or yes/no is "is one of", and a number or a date takes `{from, to}`. The tenant is checked on both
     * the value and the field row, on top of the global scope.
     *
     * @param  array<string, mixed>  $wanted
     */
    /** @param array<string,mixed> $wanted */
    private function applyExactAnswers(Builder $query, array $wanted): void
    {
        $fields = CustomField::where('is_active', true)->whereIn('key', array_map('strval', array_keys(array_slice($wanted, 0, 5, true))))->get()->keyBy('key');

        foreach (array_slice($wanted, 0, 5, true) as $key => $answers) {
            $field = $fields->get((string) $key);
            $values = array_values(array_unique(array_map(fn ($v) => mb_strtolower(trim((string) $v)), array_filter((array) $answers, 'is_scalar'))));

            if (! $field || $values === []) {
                $query->whereRaw('false');

                continue;
            }

            $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('custom_field_values as cfv')
                ->whereColumn('cfv.lead_id', 'leads.id')
                ->whereColumn('cfv.tenant_id', 'leads.tenant_id')
                ->where('cfv.custom_field_id', $field->id)
                ->where('cfv.tenant_id', $field->tenant_id)
                ->whereIn(DB::raw('lower(trim(cfv.value))'), $values));
        }
    }

    private function applyCustomFields(Builder $query, array $wanted): void
    {
        $wanted = array_slice($wanted, 0, 5, true);
        $fields = CustomField::where('is_active', true)->whereIn('key', array_map('strval', array_keys($wanted)))->get()->keyBy('key');

        foreach ($wanted as $key => $condition) {
            $field = $fields->get((string) $key);

            if (! $field) {
                $query->whereRaw('false');

                continue;
            }

            $query->whereExists(function ($sub) use ($field, $condition) {
                $sub->selectRaw('1')->from('custom_field_values as cfv')
                    ->whereColumn('cfv.lead_id', 'leads.id')
                    ->whereColumn('cfv.tenant_id', 'leads.tenant_id')
                    ->where('cfv.custom_field_id', $field->id)
                    ->where('cfv.tenant_id', $field->tenant_id);

                match ($field->type) {
                    'text' => $sub->where('cfv.value', 'ilike', '%'.addcslashes(trim((string) (is_array($condition) ? ($condition[0] ?? '') : $condition)), '%_\\').'%'),
                    'boolean' => $this->booleanCondition($sub, $condition),
                    'number' => $this->rangeCondition($sub, $condition, true),
                    'date' => $this->rangeCondition($sub, $condition, false),
                    default => $sub->whereIn(DB::raw('lower(cfv.value)'), array_map(fn ($v) => mb_strtolower((string) $v), array_filter((array) $condition, 'is_scalar'))),
                };
            });
        }
    }

    private function booleanCondition($sub, mixed $condition): void
    {
        $yes = in_array(mb_strtolower((string) (is_array($condition) ? ($condition[0] ?? '') : $condition)), ['1', 'true', 'yes'], true);
        $truthy = ['1', 'true'];

        $yes
            ? $sub->whereIn(DB::raw('lower(cfv.value)'), $truthy)
            : $sub->where(fn ($q) => $q->whereNull('cfv.value')->orWhereNotIn(DB::raw('lower(cfv.value)'), $truthy));
    }

    /** `{from, to}` on a number or an ISO date; anything that is not one is ignored, never an error. */
    private function rangeCondition($sub, mixed $condition, bool $numeric): void
    {
        $condition = (array) $condition;
        $from = $condition['from'] ?? null;
        $to = $condition['to'] ?? null;

        if ($numeric) {
            // The value is free text: only a well-formed number is compared, so one bad row cannot fail the query.
            $number = "(case when cfv.value ~ '^[-]{0,1}[0-9]+([.][0-9]+){0,1}$' then cfv.value::numeric end)";
            is_numeric($from) && $sub->whereRaw("$number >= ?", [$from]);
            is_numeric($to) && $sub->whereRaw("$number <= ?", [$to]);

            return;
        }

        $date = "(case when cfv.value ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}' then substr(cfv.value, 1, 10) end)";
        is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && $sub->whereRaw("$date >= ?", [$from]);
        is_string($to) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) && $sub->whereRaw("$date <= ?", [$to]);
    }

    /**
     * Days as the workspace lives them: `day_from` / `day_to` bound when a lead arrived, `won_from` / `won_to` when it was won
     * (the goals' own clock), each date read in the workspace's timezone (midnight to midnight there), unlike `date_from` / `date_to`,
     * which read the stored UTC date. A malformed date is ignored.
     *
     * @param  Builder<Lead>  $query
     */
    private function applyLocalDays(Builder $query, Request $request, User $user): void
    {
        $tz = LeadCounters::timezoneFor($user);

        foreach (['day' => 'leads.created_at', 'won' => 'leads.won_at'] as $prefix => $column) {
            foreach (['from' => ['>=', 'startOfDay'], 'to' => ['<=', 'endOfDay']] as $edge => [$op, $bound]) {
                $value = $request->input("{$prefix}_{$edge}");

                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $query->where($column, $op, CarbonImmutable::createFromFormat('Y-m-d', $value, $tz)->{$bound}()->utc()->format('Y-m-d H:i:s'));
                }
            }
        }
    }

    private function applyRuleMatch(Builder $query, string $uuid): void
    {
        $rule = Uuid::isValid($uuid) ? AutomationRule::query()->where('uuid', $uuid)->first() : null;
        $user = request()->user();

        if ($rule === null || $user === null) {
            $query->whereRaw('false');

            return;
        }

        $query->whereIn('leads.id', app(RuleMatcher::class)->forRule($rule, $user, 0)['ids'] ?: [0]);
    }

    private function applyFormAnswer(Builder $query, string $form, string $field, string $answer, mixed $from, mixed $to): void
    {
        $landing = Uuid::onlyValid([$form]) === [] ? null : LandingForm::query()->where('uuid', $form)->first();
        $ids = $landing === null ? [] : FormAnswerAnalytics::leadIds($landing, $field, $answer, $from ? (string) $from : null, $to ? (string) $to : null);

        $query->whereIn('leads.id', $ids === [] ? [0] : $ids);
    }

    private function applyFormAftercare(Builder $query, string $form, string $aftercare, mixed $from, mixed $to): void
    {
        $landing = Uuid::onlyValid([$form]) === [] ? null : LandingForm::query()->where('uuid', $form)->first();

        if ($landing === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        [$step, $bucket] = array_pad(explode('.', $aftercare, 2), 2, '');

        if (! in_array($step, FormAftercare::STEPS, true) || ! in_array($bucket, FormAftercare::BUCKETS, true)) {
            $query->where('leads.landing_form_id', $landing->id);

            return;
        }

        FormAftercare::apply($query, $landing, $step, $bucket, $from ? (string) $from : null, $to ? (string) $to : null);
    }

    private function isDay(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $query
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', (array) $request->input('status')))
            ->when($request->filled('classification'), fn ($q) => $this->applyClassification($q, (array) $request->input('classification')))
            ->when($request->filled('interest_level'), fn ($q) => $q->whereIn('interest_level', (array) $request->input('interest_level')))
            ->when($request->filled('temperature'), fn ($q) => $q->whereIn('temperature', (array) $request->input('temperature')))
            ->when($request->filled('platform'), fn ($q) => $q->whereIn('platform', (array) $request->input('platform')))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            // Exactly these leads — the ones ticked on the list. Still inside tenant, company and ownership limits.
            ->when($request->filled('ids'), fn ($q) => $q->whereIn('leads.uuid', array_slice(Uuid::onlyValid($request->input('ids')), 0, self::MAX_IDS)))
            // The leads a rule matches right now: the very set the rule's card and the builder count (RuleMatcher).
            ->when($request->filled('rule_match'), fn ($q) => $this->applyRuleMatch($q, (string) $request->input('rule_match')))
            // The people behind one answer on a form's page (FormAnswerAnalytics::leadIds): the list a number there opens.
            ->when($request->filled('answer_form') && $request->filled('answer_field') && $request->filled('answer'), fn ($q) => $this->applyFormAnswer($q, (string) $request->input('answer_form'), (string) $request->input('answer_field'), (string) $request->input('answer'), $request->input('date_from'), $request->input('date_to')))
            // The people one form brought, and (with `aftercare=step.bucket`) the ones in that state after registering: the list behind
            // a number on the form page, built by the very rule that counts it (FormAftercare). A form of another workspace matches nothing.
            ->when($request->filled('landing_form'), fn ($q) => $this->applyFormAftercare($q, (string) $request->input('landing_form'), (string) $request->input('aftercare'), $request->input('date_from'), $request->input('date_to')))
            ->when($request->filled('cf'), fn ($q) => $this->applyCustomFields($q, (array) $request->input('cf')))
            // One exact answer per field, whatever the field's type: `cfx[<key>][]=answer` (trimmed, case-folded, any of the spellings given).
            // The list behind a form-answer number (FormAnswerAnalytics), which counts the same trimmed lower-cased value.
            ->when(is_array($request->input('cfx')), fn ($q) => $this->applyExactAnswers($q, (array) $request->input('cfx')))
            ->when($request->filled('tag'), fn ($q) => $this->applyTags($q, (array) $request->input('tag')))
            // The list behind a tracking number. A link is named by its public id (another workspace's id matches nothing: the link
            // query is tenant-scoped), `touched` says whether any link claimed the lead first, `touch_channel` narrows to a channel.
            // The list behind a source's number (SourceCoverage, NonAdSources): leads with a registration from that channel in the period.
            // received = new people, duplicates = returning people, all = either (the distinct people the source brought or brought back).
            // A site, an external CRM, a QR link or an API key is narrowed by the same definition that counts it.
            ->when($request->filled('source_channel') && in_array($request->input('source_kind'), ['received', 'duplicates', 'all'], true), fn ($q) => $q->whereExists(function ($e) use ($request) {
                $e->select(DB::raw(1))->from('lead_source_events')
                    ->whereColumn('lead_source_events.lead_id', 'leads.id')
                    ->whereColumn('lead_source_events.tenant_id', 'leads.tenant_id')
                    ->where('lead_source_events.received_at', '>=', now()->subDays(max(1, min(365, (int) $request->input('source_days', 30)))));

                $channel = (string) $request->input('source_channel');
                NonAdSources::isKey($channel) ? NonAdSources::eventScope($e, $channel) : $e->where('lead_source_events.provider', $channel);

                if ($request->input('source_kind') !== 'all') {
                    $e->where('lead_source_events.was_duplicate', $request->input('source_kind') === 'duplicates');
                }
            }))
            ->when($request->filled('tracking_link'), fn ($q) => $q->whereIn('leads.first_touch_link_id', TrackingLink::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('tracking_link')))->select('id')))
            // The leads one form brought in, merged repeats left out: the list behind a form's answer numbers (FormAnswerAnalytics).
            ->when($request->filled('landing_form'), fn ($q) => $q->whereNull('leads.merged_into_id')->whereIn('leads.landing_form_id', LandingForm::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('landing_form')))->select('id')))
            ->when($request->filled('touch_channel'), fn ($q) => $q->whereIn('leads.first_touch_link_id', TrackingLink::query()->where('channel', (string) $request->input('touch_channel'))->select('id')))
            ->when(in_array((string) $request->input('touched'), ['0', '1'], true), fn ($q) => $request->input('touched') === '1' ? $q->whereNotNull('leads.first_touch_link_id') : $q->whereNull('leads.first_touch_link_id'))
            // "Reached this step or any later one", from the funnel's own conditions (LeadFunnel), so the count on a funnel and the list it opens cannot differ.
            ->when(array_key_exists((string) $request->input('funnel'), LeadFunnel::openable()), fn ($q) => $q->whereRaw(LeadFunnel::openable()[(string) $request->input('funnel')]))
            // The leads of one campaign or one ad, by the id a report row carries (another workspace's id matches nothing: both queries are tenant-scoped).
            ->when($request->filled('campaign_ref'), fn ($q) => $q->whereIn('leads.campaign_ref_id', Campaign::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('campaign_ref')))->select('id')))
            ->when($request->filled('ad_set_ref'), fn ($q) => $q->whereIn('leads.ad_set_ref_id', AdSet::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('ad_set_ref')))->select('id')))
            ->when($request->filled('ad_ref'), fn ($q) => $q->whereIn('leads.ad_ref_id', Ad::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('ad_ref')))->select('id')))
            // One branch of the ad hierarchy by the platform's own ids (AdHierarchy), the list behind a hierarchy row's number.
            ->when(is_array($request->input('hier')), fn ($q) => AdHierarchy::apply($q, (array) $request->input('hier')))
            // One class of "where did it come from" (LeadOrigins), the list behind the direct / unknown / attributed split.
            ->when($request->filled('origin'), fn ($q) => LeadOrigins::apply($q, (array) $request->input('origin')))
            // How sure the attribution is (AdHierarchy::ATTRIBUTION), the list behind the ad page's verified / inferred / unattributed split.
            ->when($request->filled('attribution'), fn ($q) => AdHierarchy::applyAttribution($q, (array) $request->input('attribution')))
            // The leads whose ad's creative has one stored trait (format, call to action, text length): the list behind the content comparison.
            ->when(is_array($request->input('trait')), function ($q) use ($request) {
                foreach (array_intersect_key((array) $request->input('trait'), array_flip(AdHierarchy::TRAITS)) as $trait => $value) {
                    is_scalar($value) && AdHierarchy::applyTrait($q, (string) $trait, (string) $value);
                }
            })
            ->when($request->filled('campaign_name'), fn ($q) => $q->where('campaign_name', $request->input('campaign_name')))
            // The platform's own id for a campaign or an ad, as the recommended-action scopes count it (leads.campaign_id, leads.ad_id).
            // Not the same as campaign_ref/ad_ref above, which follow the link to a Mohtam campaign row; a lead can carry one and not the other.
            ->when($request->filled('campaign_id'), fn ($q) => $q->where('leads.campaign_id', (string) $request->input('campaign_id')))
            ->when($request->filled('adset_id'), fn ($q) => $q->where('leads.adset_id', (string) $request->input('adset_id')))
            ->when($request->filled('ad_id'), fn ($q) => $q->where('leads.ad_id', (string) $request->input('ad_id')))
            // The way the customer asked to be reached (a column the lead already has); the breakdown's "contact method" rows open this list.
            ->when($request->filled('preferred_channel'), fn ($q) => $q->whereIn('leads.preferred_channel', array_map('strval', (array) $request->input('preferred_channel'))))
            ->when($request->filled('country') && isset(LeadBreakdown::geo()['country']), fn ($q) => $q->whereIn('leads.country', array_map('strval', (array) $request->input('country'))))
            ->when($request->filled('region') && isset(LeadBreakdown::geo()['region']), fn ($q) => $q->whereIn('leads.region', array_map('strval', (array) $request->input('region'))))
            ->when($request->filled('city') && isset(LeadBreakdown::geo()['city']), fn ($q) => $q->whereIn('leads.city', array_map('strval', (array) $request->input('city'))))
            ->when($request->filled('geo_source') && isset(LeadBreakdown::geo()['geo_source']), fn ($q) => $q->whereIn('leads.geo_source', array_map('strval', (array) $request->input('geo_source'))))
            ->when($request->filled('geo_precision') && isset(LeadBreakdown::geo()['geo_precision']), fn ($q) => $q->whereIn('leads.geo_precision', array_map('strval', (array) $request->input('geo_precision'))))
            // What a rep actually did first (from the activity log): the same expression the breakdown counts.
            ->when($request->filled('contact_method'), function ($q) use ($request) {
                $methods = array_values(array_intersect(array_map('strval', (array) $request->input('contact_method')), LeadBreakdown::CONTACT_METHODS));

                return $q->whereRaw(LeadBreakdown::contactMethodSql().' in ('.implode(',', array_fill(0, max(1, count($methods)), '?')).')', $methods ?: ['-']);
            })
            // What the buyer told the form (exact values the column already holds): the breakdown's rows open these lists.
            ->when($request->filled('purchase_purpose'), fn ($q) => $q->whereIn('leads.purchase_purpose', array_map('strval', (array) $request->input('purchase_purpose'))))
            ->when($request->filled('payment_method'), fn ($q) => $q->whereIn('leads.payment_method', array_map('strval', (array) $request->input('payment_method'))))
            ->when($request->filled('purchase_timeline'), fn ($q) => $q->whereIn('leads.purchase_timeline', array_map('strval', (array) $request->input('purchase_timeline'))))
            ->when($request->filled('bedrooms'), fn ($q) => $q->whereIn('leads.bedrooms', array_map('strval', (array) $request->input('bedrooms'))))
            // The newest attempt's result and channel, as the breakdown counts them.
            ->when($request->filled('attempt_result'), fn ($q) => $q->whereRaw(LeadBreakdown::attemptSql('attempt_result').' in ('.implode(',', array_fill(0, count((array) $request->input('attempt_result')), '?')).')', array_map('strval', array_values((array) $request->input('attempt_result')))))
            ->when($request->filled('attempt_channel'), fn ($q) => $q->whereRaw(LeadBreakdown::attemptSql('attempt_channel').' in ('.implode(',', array_fill(0, count((array) $request->input('attempt_channel')), '?')).')', array_map('strval', array_values((array) $request->input('attempt_channel')))))
            // The budget band the breakdown counts: the same expression, so a band's count is the length of its list.
            ->when($request->filled('budget_band'), function ($q) use ($request) {
                $bands = array_values(array_intersect(array_map('strval', (array) $request->input('budget_band')), array_keys(LeadBreakdown::BUDGET_BANDS)));

                return $q->whereRaw(LeadBreakdown::budgetBandSql().' in ('.implode(',', array_fill(0, max(1, count($bands)), '?')).')', $bands ?: ['-']);
            })
            ->when($request->filled('project_id'), fn ($q) => $q->whereHas('project', fn ($p) => $p->whereIn('uuid', Uuid::onlyValid($request->input('project_id')))))
            ->when($request->filled('assigned_to'), function ($q) use ($request) {
                $values = (array) $request->input('assigned_to');
                $ids = Uuid::onlyValid($values);

                if (in_array('unassigned', $values, true)) {
                    return $q->where(fn ($inner) => $inner
                        ->whereNull('assigned_to')
                        ->orWhereHas('assignee', fn ($u) => $u->whereIn('uuid', $ids)));
                }

                return $q->whereHas('assignee', fn ($u) => $u->whereIn('uuid', $ids));
            })
            // Leads handed to their current owner since a date, live ones only: the list behind the fairness view's «وصله».
            ->when($request->filled('assigned_from'), fn ($q) => LeadCounters::receivedSince($q, $request->date('assigned_from')->toDateString()))
            // The dashboard journey's two window steps: the same predicate the count uses, from the workspace's own midnight.
            ->when($request->filled('arrived_from'), fn ($q) => JourneyWindow::arrived($q, WorkspaceDay::startOf($request->date('arrived_from')->toDateString())))
            ->when($request->filled('reached_from'), fn ($q) => JourneyWindow::reached($q, WorkspaceDay::startOf($request->date('reached_from')->toDateString())))
            // Calendar days are the workspace's own (Riyadh's "yesterday" starts at 21:00 UTC), never the UTC date of the stored time.
            ->when($request->filled('date_from'), fn ($q) => $q->where('leads.created_at', '>=', WorkspaceDay::startOf($request->date('date_from')->toDateString())))
            ->when($request->filled('date_to'), fn ($q) => $q->where('leads.created_at', '<=', WorkspaceDay::endOf($request->date('date_to')->toDateString())))
            // Since the campaign went live: from the workspace day of the earliest start among the campaigns picked (none started: no limit).
            ->when($request->boolean('since_launch') && $request->filled('campaign_ref'), function ($q) use ($request) {
                $start = Campaign::query()->whereIn('uuid', Uuid::onlyValid((array) $request->input('campaign_ref')))->whereNotNull('starts_at')->min('starts_at');

                return $start === null ? $q : $q->where('leads.created_at', '>=', WorkspaceDay::startOf(Carbon::parse($start)->setTimezone(WorkspaceDay::zone())->toDateString()));
            })
            // The links centre's «how they arrived» rows open this: the same eligibility and the same CASE as EntryLevels counts by.
            ->when(in_array($request->input('entry_level'), EntryLevels::LEVELS, true), fn ($q) => $q->whereRaw(LeadCounters::rule('attribution_eligible'))->whereRaw('('.EntryLevels::caseSql().') = ?', [(string) $request->input('entry_level')]))
            ->when($request->boolean('priority'), fn ($q) => LeadCounters::apply($q, 'priority'))
            ->when($request->boolean('wrong_fit'), fn ($q) => LeadCounters::apply($q, 'wrong_fit'))
            ->when($request->boolean('open'), fn ($q) => LeadCounters::apply($q, 'open'))
            // The pipeline board's stalled counts open this: the same SQL as the count (LeadCounters 'stalled').
            ->when($request->boolean('stalled'), fn ($q) => LeadCounters::apply($q, 'stalled'))
            // Leads with an expected value entered (or, with `0`, still without one).
            ->when($request->filled('has_value'), fn ($q) => $request->boolean('has_value')
                ? $q->whereNotNull('leads.expected_value_minor')
                : $q->whereNull('leads.expected_value_minor'))
            // Why a lost lead was lost: the workspace's own reason key, or `unspecified` for none chosen.
            ->when($request->filled('lost_reason'), function ($q) use ($request) {
                $keys = array_map('strval', (array) $request->input('lost_reason'));
                $ids = LostReason::query()->whereIn('key', $keys)->pluck('id');

                return $q->where(fn ($inner) => $inner
                    ->whereIn('leads.lost_reason_id', $ids)
                    ->when(in_array('unspecified', $keys, true), fn ($w) => $w->orWhereNull('leads.lost_reason_id')));
            })
            // The lists the discovery findings open: the detector counts with the same conditions (FindingLists).
            ->when($request->boolean('fresh'), fn ($q) => FindingLists::fresh($q))
            ->when($this->isDay($request->input('idle_before')), fn ($q) => FindingLists::idleBefore($q, (string) $request->input('idle_before')))
            ->when($this->isDay($request->input('outcome_blank_from')) && $this->isDay($request->input('outcome_blank_to')), fn ($q) => FindingLists::outcomeBlank($q, (string) $request->input('outcome_blank_from'), (string) $request->input('outcome_blank_to')))
            ->when($request->boolean('overdue'), fn ($q) => $q->overdueFollowUp())
            // The named lists (needs a person, hot, first contact overdue, and the rest): the same
            // SQL the counts behind the dashboard cards and the segments use. See LeadCounters.
            ->when($request->filled('view'), fn ($q) => LeadViews::apply($q, (string) $request->input('view'), LeadCounters::timezoneFor($request->user()), LeadCounters::targetFor($request->user()), (int) $request->user()?->id))
            ->when($request->boolean('unassigned'), fn ($q) => LeadCounters::apply($q, 'unassigned'))
            // Arrived and still untouched past the workspace's own target. The
            // dashboard panel links here, so the list has to mean the same thing
            // the number did.
            // Leads who answered us — the first stage the customer controls.
            ->when($request->boolean('replied'), fn ($q) => LeadCounters::apply($q, 'replied'))
            // The project cards and the funnel both link here.
            ->when($request->filled('qualification_status'), fn ($q) => $q->whereIn(
                'qualification_status',
                (array) $request->input('qualification_status'),
            ))
            // The contact-coverage board opens these: the cohort rules are LeadCounters' own (with date_from/date_to).
            ->when(in_array($request->input('contact'), ['attempted', 'unattempted', 'reached', 'attempted_in_target', 'cohort_contacted', 'cohort_replied', 'cohort_unanswered'], true) && ! $request->boolean('history'),
                fn (Builder $q) => LeadCounters::apply($q, (string) $request->input('contact'), 'UTC', LeadCounters::targetFor($request->user())))
            // The qualified cohort of a period (with date_from/date_to): what a before/after outcome counts, by LeadCounters' own rule.
            ->when($request->input('cohort') === 'qualified', fn (Builder $q) => LeadCounters::apply($q, 'cohort_qualified'))
            // The team board's «late»: the lead's own first-contact deadline or an overdue follow-up, the one definition (LateLeads).
            ->when($request->boolean('late'), fn (Builder $q) => LateLeads::applyLate($q, $request->user()?->tenant?->settings, LeadCounters::timezoneFor($request->user()), LeadCounters::targetFor($request->user())))
            ->when($request->boolean('awaiting_contact'), fn (Builder $q) => LeadCounters::apply($q, 'awaiting_contact', 'UTC', LeadCounters::targetFor($request->user())))
            /*
             * The drill-down behind the data quality screen. One parameter
             * rather than six, so a number on that screen opens exactly the
             * rows it counted — a count whose list disagrees with it is worse
             * than no count, because somebody will trust one of the two.
             */
            ->when($request->filled('data_issue'), fn ($q) => match ($request->input('data_issue')) {
                'unreachable_phones' => $q->whereNull('phone_normalized')
                    ->where('status', '!=', LeadStatus::Invalid->value),
                // By email: a duplicate phone cannot be inserted at all.
                'duplicates' => $q->whereNotNull('email')->where('email', '!=', '')
                    ->whereIn('email', function ($sub) {
                        $sub->from('leads')
                            ->select('email')
                            ->whereNull('deleted_at')
                            ->whereNotNull('email')
                            ->groupBy('tenant_id', 'email')
                            ->havingRaw('count(*) > 1');
                    }),
                'missing_attribution' => $q->whereNull('platform')->whereNull('source'),
                /*
                 * Open *and* unassigned. The plain `unassigned` filter means
                 * something looser, and the data quality count means this — two
                 * numbers that disagree about the same word is how a dashboard
                 * stops being believed.
                 */
                'unassigned' => $q->whereNull('assigned_to')
                    ->whereIn('status', LeadStatus::openValues()),
                // The leads behind a sale no ad platform can be told about.
                'unmatchable_conversions' => $q->whereIn('id', function ($sub) {
                    $sub->from('conversion_exports')
                        ->select('lead_id')
                        ->where('status', ConversionExport::UNMATCHABLE);
                }),
                'missing_project' => $q->whereNull('leads.project_id')->whereIn('status', LeadStatus::openValues()),
                'missing_campaign' => $q->whereNotNull('platform')
                    ->whereNull('campaign_name')->whereNull('campaign_id'),
                'stale' => $q->whereIn('status', LeadStatus::openValues())
                    ->where('leads.created_at', '<', now()->subDays(14))
                    ->where(fn ($inner) => $inner->whereNull('last_contact_at')
                        ->orWhere('last_contact_at', '<', now()->subDays(14))),
                default => $q,
            })
            ->when($request->filled('follow_up'), function ($q) use ($request) {
                return match ($request->input('follow_up')) {
                    'today' => $q->whereBetween('next_follow_up_at', [WorkspaceDay::start(), WorkspaceDay::end()]),
                    'overdue' => $q->overdueFollowUp(),
                    'upcoming' => $q->where('next_follow_up_at', '>', WorkspaceDay::end()),
                    default => $q,
                };
            });
    }

    private function applySort(Builder $query, Request $request): void
    {
        $sort = $request->string('sort', 'created_at')->toString();
        $direction = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';

        if (! in_array($sort, self::SORTABLE, true)) {
            $sort = 'created_at';
        }

        $query->orderBy($sort, $direction)->orderBy('id', 'desc');
    }
}
