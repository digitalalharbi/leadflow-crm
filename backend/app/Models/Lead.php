<?php

namespace App\Models;

use App\Domain\Automation\ActionLog;
use App\Domain\Automation\FollowUpPlanner;
use App\Domain\Leads\InterestEngine;
use App\Domain\Leads\LeadCounters;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Privacy\SuppressionList;
use App\Domain\Qualification\QualificationEngine;
use App\Domain\Tracking\EventRecorder;
use App\Domain\Tracking\EventType;
use App\Domain\Visits\VisitWorkflow;
use App\Enums\LeadStatus;
use App\Enums\LeadTemperature;
use App\Enums\QualificationStatus;
use App\Events\LeadSignal;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\ExcludesTestLeads;
use App\Models\Scopes\ProjectScope;
use App\Services\AuditLogger;
use App\Services\Leads\PhoneLanguage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lead extends Model
{
    use BelongsToTenant, HasFactory, HasUuid, SoftDeletes;

    /**
     * One invariant, enforced where nobody can route around it.
     *
     * A lead whose status says it was contacted but whose `first_contact_at`
     * is null is a lead the product contradicts itself about: the badge reads
     * the status and says "contacted", the work queue reads the timestamp and
     * says "new lead, never touched". A rep who sees both trusts neither.
     *
     * Three controllers each remembered to set the timestamp by hand, and the
     * automation engine — which can move a lead to any stage on a customer's
     * instruction — did not. Rather than add a fourth place to remember, the
     * rule lives on the model: any save that leaves the lead in a status that
     * means contact happened backfills the timestamp.
     *
     * `now()` is an approximation when some other path skipped the timestamp,
     * but it is a defensible one and it is never a contradiction.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new ProjectScope);

        /*
         * A score that moved is a trigger: "score reached 80 → priority" is the
         * most common rule anybody writes. Quiet saves stay quiet, and the
         * engine's depth limit stops a rule that moves the score from looping.
         */
        static::updated(function (Lead $lead) {
            if ($lead->wasChanged('score')) {
                LeadSignal::dispatch($lead, 'lead.score_changed', [
                    'from' => (int) $lead->getOriginal('score'),
                    'to' => (int) $lead->score,
                ]);
            }
        });

        /*
         * The workspace's own qualification rules, when on, follow the lead: a first contact, an answer, a
         * budget or a city changes what they can say. Only the facts they read start it, and the verdict is
         * saved quietly, so it cannot start itself again.
         */
        static::updated(function (Lead $lead) {
            if ($lead->wasChanged(['first_contact_at', 'first_response_at', 'budget_min', 'budget_max', 'city', 'platform', 'source',
                'purchase_purpose', 'payment_method', 'financing_status', 'preferred_property_type', 'preferred_location', 'purchase_timeline'])) {
                app(QualificationEngine::class)->apply($lead);
            }
        });

        static::addGlobalScope(new ExcludesTestLeads);
        static::addGlobalScope(new CompanyScope);

        static::saved(fn (self $lead) => ImportantAlerts::leadSaved($lead));

        // A number or address on the company's do-not-contact list arrives already opted out.
        static::creating(fn (self $lead) => app(SuppressionList::class)->applyTo($lead));
        // And one that arrives later, by an edit, a backfill or a merge.
        static::updating(function (self $lead) {
            if ($lead->isDirty(['email', 'phone_normalized'])) {
                app(SuppressionList::class)->applyTo($lead);
            }
        });

        static::saving(function (self $lead) {
            /*
             * One instant for everything this save stamps. A new lead's own arrival is that instant too: reading the clock again
             * for each stamp let a qualification land a second before the arrival it belongs to whenever the two reads straddled
             * a second boundary (the column keeps whole seconds), so a lead looked qualified before it existed.
             */
            $at = $lead->exists ? now() : ($lead->created_at ?? $lead->freshTimestamp());

            if (! $lead->exists && $lead->created_at === null) {
                $lead->created_at = $at;
            }

            // The clock "time in stage" reads. A new lead starts it on arrival.
            if (! $lead->exists || $lead->isDirty('status')) {
                $lead->stage_entered_at = $at;
            }

            if ($lead->first_contact_at === null && $lead->status?->impliesContactWasMade()) {
                $lead->first_contact_at = $at;
            }

            /*
             * The funnel chart counts `qualified_at` and the velocity chart
             * measures two of its three steps from it. Only the qualification
             * screen ever set it — so a lead qualified from the work queue, by
             * a rule, or by a manager changing the stage was missing from both,
             * and for a workspace that works its leads through "اعمل الآن" the
             * middle of the funnel was permanently near zero.
             */
            if ($lead->qualified_at === null && $lead->status?->impliesQualificationHappened()) {
                $lead->qualified_at = $at;
            }

            /*
             * The dashboard counts a reply as `first_response_at is not null`
             * and the sales report measures time-to-first-reply from it, so a
             * lead moved to "replied" by anything other than an inbound message
             * was a reply nothing could see.
             *
             * Never before the contact it answers: a reply stamped earlier than
             * the first contact makes the response time negative, and the
             * report drops those rows as a clock that ran backwards.
             */
            if ($lead->first_response_at === null && $lead->status?->impliesLeadResponded()) {
                $lead->first_response_at = max($at, $lead->first_contact_at ?? $at);
            }

            /*
             * An owner and the moment they got it travel together. The
             * assignment service sets both; everything that writes
             * `assigned_to` directly — an import, a rule, a correction — set
             * only one, leaving a lead that is owned since never, or one that
             * is unowned and still carries the hour it was handed over.
             */
            if ($lead->assigned_to === null) {
                $lead->assigned_at = null;
            } elseif ($lead->assigned_at === null) {
                $lead->assigned_at = now();
            }

            self::reconcileClosedState($lead);
        });

        static::saved(function (self $lead) {
            if ($lead->wasChanged('status') && $lead->status?->isClosed()) {
                self::cancelPromisedWork($lead);
            }

            // The sale is an event on the lead's trail: what the ad platform is told, and what a
            // tracking link's revenue is made of. Never allowed to break the save.
            if ($lead->wasChanged('status') && $lead->status === LeadStatus::Won) {
                app(EventRecorder::class)->outcome($lead, EventType::Won, ['deal_value_minor' => $lead->deal_value_minor]);
            }

            // Lost is the same: however it was closed, it is one event on the trail.
            if ($lead->wasChanged('status') && $lead->status === LeadStatus::Lost) {
                app(EventRecorder::class)->outcome($lead, EventType::Lost, array_filter(['reason' => $lead->lost_reason_id]));
            }

            // What the sale was worth is an event of its own, so an amount that is corrected later is a new figure for the
            // platforms to optimise on — each distinct amount once.
            if ($lead->status === LeadStatus::Won && ($lead->wasChanged('status') || $lead->wasChanged('deal_value_minor')) && (int) $lead->deal_value_minor > 0) {
                app(EventRecorder::class)->outcome($lead, EventType::Revenue, ['deal_value_minor' => (int) $lead->deal_value_minor], (string) $lead->deal_value_minor);
            }

            // What a sale was worth is money on the record: who changed it, and from what to what.
            if ($lead->wasChanged('deal_value_minor') && ! $lead->wasRecentlyCreated) {
                try {
                    app(AuditLogger::class)->log('lead.deal_value_changed', auth()->user(), $lead, [
                        'lead' => $lead->full_name, 'before' => $lead->getPrevious()['deal_value_minor'] ?? null, 'after' => $lead->deal_value_minor,
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            // They asked to come and see it: that is a visit waiting for a time, in the visits list from now.
            if (($lead->wasRecentlyCreated || $lead->wasChanged('appointment_interest')) && $lead->appointment_interest && ! $lead->status?->isClosed()) {
                try {
                    app(VisitWorkflow::class)->request($lead, null, 'customer');
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            // Something that moves how interested they are: a visit or a reservation asked for, a channel
            // lost, the sale, a person's word. (Quiet saves from the engine itself do not come back here.)
            if ($lead->wasChanged(['appointment_interest', 'reservation_intent', 'whatsapp_opt_out_at', 'email_opt_out_at', 'email_bounced_at', 'status', 'interest_override', 'qualification_status'])) {
                InterestEngine::touch($lead->id, 'lead_changed');
            }

            // Who can be reached changed: the follow-up plan lays out again, or ends.
            if ($lead->wasChanged(['whatsapp_opt_out_at', 'email_opt_out_at', 'email_bounced_at']) && ! $lead->wasRecentlyCreated) {
                try {
                    app(FollowUpPlanner::class)->contactChanged($lead);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * A closed lead carries the marks of how it closed, and only those.
     *
     * The status controller set these by hand and got them right. Nothing else
     * did: the automation engine's `change_stage` writes
     * `forceFill(['status' => $to])->save()`, so a rule that moved a lead to
     * won left `won_at` null — and `won_at` is what the velocity chart, the
     * conversion analysis and the revenue attribution all count. A sale closed
     * by automation was invisible to every report that measures sales.
     *
     * Rather than teach each caller to remember, the rule lives here with the
     * contact-state one. `now()` is an approximation when some other path
     * skipped the stamp; it is never a contradiction, which the alternative is.
     *
     * The clearing half matters as much. A lead dragged back out of won still
     * holding `won_at` and its deal value stays in the revenue a campaign is
     * credited with — visibly gone from the pipeline and still counted in the
     * return.
     */
    private static function reconcileClosedState(self $lead): void
    {
        $status = $lead->status;

        if ($status === LeadStatus::Won) {
            $lead->won_at ??= now();
            $lead->lost_at = null;
            $lead->lost_reason_id = null;
            $lead->lost_note = null;

            return;
        }

        if ($status === LeadStatus::Lost) {
            $lead->lost_at ??= now();
            $lead->won_at = null;
            // A deal that is no longer won has no value to credit anybody with.
            $lead->deal_value_minor = null;

            return;
        }

        $lead->won_at = null;
        $lead->lost_at = null;
        $lead->lost_reason_id = null;
        $lead->lost_note = null;
        $lead->deal_value_minor = null;
    }

    /**
     * A closed lead stops being chased, including by things promised earlier.
     *
     * A rule can now say "and in two days, send a WhatsApp". If the lead buys
     * tomorrow, that message must not arrive — messaging somebody who has
     * already bought is the complaint that costs a workspace its trust in the
     * tool, and it is the same reasoning that cancels pending follow-ups.
     *
     * On the model rather than at each closing path, because there are four of
     * them: the status endpoint, the work queue, an automation rule, and an
     * import. The job re-checks closure as well, but that would leave the trace
     * saying "pending" for two days about something that is already decided.
     */
    /**
     * The customer answered, so every step that was waiting for them not to is
     * void. Cancelled now rather than when it would have run, so the trace
     * says so the moment it stops being true.
     */
    public function stopWaitingForReply(): void
    {
        ScheduledAction::withoutGlobalScopes()
            ->where('lead_id', $this->id)
            ->where('status', ScheduledAction::PENDING)
            ->get()
            ->filter(fn (ScheduledAction $action) => ($action->action['unless'] ?? null) === 'replied')
            ->each(function (ScheduledAction $action) {
                $action->resolve(ScheduledAction::CANCELLED, 'ردّ العميل — لم تعد هذه الخطوة لازمة.');
                app(ActionLog::class)->resolveScheduled($action->id, $action->action ?? [], [], 'ردّ العميل — لم تعد هذه الخطوة لازمة.');
            });
    }

    protected static function cancelPromisedWork(self $lead): void
    {
        ScheduledAction::withoutGlobalScopes()
            ->where('lead_id', $lead->id)
            ->where('status', ScheduledAction::PENDING)
            ->get()
            ->each(function (ScheduledAction $action) {
                $action->resolve(ScheduledAction::CANCELLED, 'أُغلق العميل قبل موعد التنفيذ.');
                app(ActionLog::class)->resolveScheduled($action->id, $action->action ?? [], [], 'أُغلق العميل قبل موعد التنفيذ.');
            });
    }

    /** Automation is talking to this lead; reps see it only if it turns hot. */
    public const AUTOMATION_NURTURING = 'nurturing';

    /** A person's turn — and `needs_human_reason` says why. */
    public const AUTOMATION_HANDED_OFF = 'handed_off';

    /** Why a lead was handed to a person, in the words a rep would use. */
    public static function handOffWords(?string $reason): string
    {
        return match ($reason) {
            'replied' => 'ردّ العميل',
            'qualified' => 'اجتاز التأهيل',
            'no_reply' => 'لم يرد على الرسائل الآلية',
            'unreached' => 'لم تصله أي رسالة آلية',
            'asked_for_human' => 'طلب التحدث مع شخص',
            'delivery_failed' => 'تعذّر الوصول إليه آليًا على القناتين',
            default => 'يحتاج تدخلًا بشريًا',
        };
    }

    protected $fillable = [
        'assigned_to', 'project_id',
        'first_name', 'last_name', 'full_name',
        'phone', 'phone_normalized', 'email', 'city', 'country', 'region', 'geo_source', 'geo_precision', 'geo_backfilled_at',
        'platform', 'source',
        'campaign_name', 'campaign_id', 'campaign_ref_id', 'ad_set_ref_id', 'ad_ref_id', 'adset_name', 'adset_id',
        'ad_name', 'ad_id', 'asset_external_id', 'form_name', 'form_id', 'payload_schema', 'product_id',
        'click_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'status', 'is_test', 'temperature', 'score',
        'qualification_status', 'qualified_at', 'appointment_interest',
        'qualification_source', 'qualification_reason', 'qualification_note', 'qualification_explain', 'qualification_decided_at', 'qualification_decided_by',
        'budget_min', 'budget_max',
        'purchase_purpose', 'payment_method', 'financing_status',
        'preferred_property_type', 'preferred_location', 'purchase_timeline',
        'transaction_type', 'preferred_unit_type', 'consent_note', 'preferred_district', 'bedrooms', 'area_sqm', 'nationality', 'preferred_channel', 'reservation_intent', 'interested_property_id',
        'next_follow_up_at', 'last_contact_at', 'assigned_at',
        'first_contact_at', 'first_response_at',
        'whatsapp_opt_in_at', 'whatsapp_opt_out_at',
        'won_at', 'lost_at', 'lost_reason_id', 'lost_note', 'deal_value_minor', 'expected_value_minor', 'stage_entered_at', 'merged_into_id', 'merged_at',
        'provider', 'provider_lead_id', 'provider_payload',
        'created_by', 're_engaged_count',
    ];

    /** Raw provider payloads can contain PII and are never exposed by the API resource. */
    protected $hidden = ['provider_payload'];

    protected function casts(): array
    {
        return [
            'email_bounced_at' => 'datetime',
            'handed_off_at' => 'datetime',
            'stage_entered_at' => 'datetime',
            'facts_at' => 'datetime',
            'follow_up_plan' => 'array',
            'tags' => 'array',
            'follow_up_planned_at' => 'datetime',
            'status' => LeadStatus::class,
            'temperature' => LeadTemperature::class,
            'qualification_status' => QualificationStatus::class,
            'score' => 'integer',
            'appointment_interest' => 'boolean',
            'reservation_intent' => 'boolean',
            'first_touch_at' => 'datetime',
            'last_customer_message_at' => 'datetime',
            'interest_signals' => 'array',
            'interest_at' => 'datetime',
            'interest_level_changed_at' => 'datetime',
            'click_ids' => 'array',
            'last_touch_at' => 'datetime',
            'bedrooms' => 'integer',
            'area_sqm' => 'decimal:2',
            'budget_min' => 'decimal:2',
            'budget_max' => 'decimal:2',
            'next_follow_up_at' => 'datetime',
            'last_contact_at' => 'datetime',
            'qualified_at' => 'datetime',
            'qualification_explain' => 'array',
            'qualification_decided_at' => 'datetime',
            'first_contact_at' => 'datetime',
            'first_attempt_at' => 'datetime',
            'first_reached_at' => 'datetime',
            'first_response_at' => 'datetime',
            'whatsapp_opt_in_at' => 'datetime',
            'whatsapp_opt_out_at' => 'datetime',
            'email_opt_out_at' => 'datetime',
            'assigned_at' => 'datetime',
            'won_at' => 'datetime',
            'deal_value_minor' => 'integer',
            'expected_value_minor' => 'integer',
            'lost_at' => 'datetime',
            'provider_payload' => 'array',
            're_engaged_count' => 'integer',
        ];
    }

    public function inboxConversation(): HasOne
    {
        return $this->hasOne(InboxConversation::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** The one screen that shows the lead created to prove the setup works. */
    public function scopeWithTestLeads($query)
    {
        return $query->withoutGlobalScope(ExcludesTestLeads::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lostReason(): BelongsTo
    {
        return $this->belongsTo(LostReason::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(LeadMessage::class);
    }

    /**
     * The language this lead is likely to want, read off their number.
     *
     * Derived rather than stored, so it can never disagree with the phone it
     * was derived from — a number corrected after import would otherwise leave
     * a stale language behind on the row, and the first thing anybody would do
     * with that is route a customer on it.
     *
     * Null means the number says nothing, which is a real answer and not a
     * missing one: see PhoneLanguage.
     */
    public function language(): ?string
    {
        return app(PhoneLanguage::class)->for($this->phone_normalized);
    }

    /** Whether this lead may still be messaged. Opt-out is final until re-opt-in. */
    public function acceptsWhatsapp(): bool
    {
        return $this->whatsapp_opt_out_at === null;
    }

    /**
     * Whether this lead can be emailed at all: there is an address, and they
     * have not asked us to stop. Opt-out is final until somebody re-opts them in.
     */
    public function acceptsEmail(): bool
    {
        // A bounced address is not an address: writing to it again only teaches
        // the provider that this workspace sends to dead mailboxes.
        return filled($this->email) && $this->email_opt_out_at === null && $this->email_bounced_at === null;
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LeadActivity::class)->latest();
    }

    public function notes(): HasMany
    {
        return $this->hasMany(LeadNote::class)->latest();
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class);
    }

    /** The campaign row this lead was attributed to (see CampaignResolver). */
    public function campaignRef(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_ref_id');
    }

    public function adSetRef(): BelongsTo
    {
        return $this->belongsTo(AdSet::class, 'ad_set_ref_id');
    }

    public function adRef(): BelongsTo
    {
        return $this->belongsTo(Ad::class, 'ad_ref_id');
    }

    public function landingForm(): BelongsTo
    {
        return $this->belongsTo(LandingForm::class, 'landing_form_id');
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class)->orderBy('scheduled_at');
    }

    public function sourceEvents(): HasMany
    {
        return $this->hasMany(LeadSourceEvent::class)->latest('received_at');
    }

    public function customFieldValues(): HasMany
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    /** Sales reps only ever see leads assigned to them. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllLeads()) {
            return $query;
        }

        return $query->where('leads.assigned_to', $user->id);
    }

    /** A follow-up promised and not done. The one rule is LeadCounters' `overdue`. */
    public function scopeOverdueFollowUp(Builder $query): Builder
    {
        return LeadCounters::apply($query, 'overdue');
    }

    /** Open and hot. The one rule is LeadCounters' `hot`. */
    public function scopeHot(Builder $query): Builder
    {
        return LeadCounters::apply($query, 'hot');
    }

    /** First contact overdue: open, new, never contacted, past the workspace's target. */
    public function scopeAwaitingFirstContact(Builder $query, int $targetMinutes = LeadCounters::DEFAULT_TARGET_MINUTES): Builder
    {
        return LeadCounters::apply($query, 'awaiting_contact', 'UTC', $targetMinutes);
    }

    /** One of the named rules in LeadCounters, as a filter. */
    public function scopeInView(Builder $query, string $key, string $timezone = 'UTC', int $targetMinutes = LeadCounters::DEFAULT_TARGET_MINUTES): Builder
    {
        return LeadCounters::apply($query, $key, $timezone, $targetMinutes);
    }

    public function isOpen(): bool
    {
        return ! $this->status->isClosed();
    }
}
