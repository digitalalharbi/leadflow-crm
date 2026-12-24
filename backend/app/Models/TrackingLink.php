<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A link that knows what it is for: `/t/{token}`.
 *
 * The token is public and says nothing; everything the link means lives here — the project, the
 * property, the campaign, the ad, the rep, the partner, the channel — so a billboard, a broker's
 * WhatsApp message and a Meta ad can all send people to the same page and still be told apart.
 */
class TrackingLink extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope(new ProjectScope);
        static::addGlobalScope(new CompanyScope);

        // A page's own links are made by the page, not the wizard: they still need an address of their own.
        static::creating(function (self $link) {
            $link->token ??= Str::random(10);
        });
    }

    use BelongsToTenant, HasUuid, SoftDeletes;

    public const CHANNELS = ['meta', 'tiktok', 'snapchat', 'google', 'x', 'linkedin', 'whatsapp', 'landing_page', 'portal', 'email', 'sms', 'influencer', 'broker', 'qr', 'other'];

    public const KINDS = ['link', 'qr'];

    /** Where a click goes: on to an address of the workspace's, or to a landing page of ours. */
    public const MODES = ['redirect', 'landing'];

    /** What a QR code is printed on, so a stack of flyers and a billboard can be told apart. */
    public const PLACEMENTS = ['project', 'property', 'event', 'billboard', 'rep', 'broker', 'other'];

    protected $fillable = [
        'token', 'name', 'kind', 'mode', 'landing_form_id', 'channel', 'project_id', 'property_id', 'campaign_id', 'ad_id', 'creative_id', 'user_id', 'partner_id', 'placement',
        'landing_page', 'branch', 'destination_url', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'custom_params',
        'is_active', 'expires_at', 'created_by', 'destination_type', 'link_source', 'wa_number', 'wa_text', 'wa_ref', 'revision',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'expires_at' => 'datetime', 'custom_params' => 'array', 'link_source' => 'array', 'revision' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class)->withTrashed();
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function ad(): BelongsTo
    {
        return $this->belongsTo(Ad::class);
    }

    public function creative(): BelongsTo
    {
        return $this->belongsTo(Creative::class);
    }

    public function rep(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class)->withTrashed();
    }

    public function landingForm(): BelongsTo
    {
        return $this->belongsTo(LandingForm::class)->withTrashed();
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(TrackingLinkRevision::class)->orderByDesc('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TrackingEvent::class);
    }

    /** Whether the link still sends anyone anywhere. */
    public function isLive(): bool
    {
        // `trashed()` as well: the lookup that finds a link by its public token lifts every global scope
        // (it has no tenant yet), and that lifts the soft-delete one too.
        return ! $this->trashed() && $this->is_active && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /** The URL that goes in the ad, the QR code, the broker's message. */
    public function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/t/'.$this->token;
    }
}
