<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Tracking\AdMacros;
use App\Domain\Tracking\CampaignLinkBoard;
use App\Domain\Tracking\DestinationGuard;
use App\Domain\Tracking\EntryLevels;
use App\Domain\Tracking\EventType;
use App\Domain\Tracking\LinkAnalytics;
use App\Domain\Tracking\LinkBreakdown;
use App\Domain\Tracking\LinkCentre;
use App\Domain\Tracking\LinkDestinationCheck;
use App\Domain\Tracking\LinkHealth;
use App\Domain\Tracking\LinkRevisions;
use App\Domain\Tracking\LinkStats;
use App\Domain\Tracking\QrCode;
use App\Domain\Tracking\TestToken;
use App\Domain\Tracking\TrackingLinks;
use App\Http\Controllers\Controller;
use App\Http\Resources\TrackingLinkResource;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\LandingForm;
use App\Models\Partner;
use App\Models\Project;
use App\Models\Property;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Models\TrackingLinkRevision;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The links a workspace hands out, and what each has done.
 *
 * Reading is for everyone who can see the workspace; making and changing a link is a manager's
 * call, because a link is a promise about where credit goes — change a campaign on a link that is
 * already printed on a billboard and every later lead is attributed to the wrong thing.
 */
class TrackingLinkController extends Controller
{
    private const WITH = ['landingForm:id,uuid,name,status', 'partner:id,uuid,name,type', 'project:id,uuid,name', 'property:id,uuid,code', 'campaign:id,uuid,name', 'ad:id,uuid,name', 'creative:id,uuid,name', 'rep:id,uuid,name'];

    public function __construct(private TrackingLinks $links, private LinkStats $stats, private AuditLogger $audit, private LinkAnalytics $analytics, private LinkHealth $health, private DestinationGuard $guard, private LinkRevisions $revisions) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', TrackingLink::class);

        $f = $request->validate([
            'channel' => ['nullable', Rule::in(TrackingLink::CHANNELS)],
            'kind' => ['nullable', Rule::in(TrackingLink::KINDS)],
            'project_id' => ['nullable', 'uuid'],
            'campaign_id' => ['nullable', 'uuid'],
            'active' => ['nullable', 'boolean'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $links = TrackingLink::query()->with(self::WITH)
            ->when($f['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['project_id'] ?? null, fn ($q, $uuid) => $q->whereIn('project_id', Project::where('uuid', $uuid)->select('id')))
            ->when($f['campaign_id'] ?? null, fn ($q, $uuid) => $q->whereIn('campaign_id', Campaign::where('uuid', $uuid)->select('id')))
            ->when(isset($f['active']), fn ($q) => $q->where('is_active', (bool) $f['active']))
            ->latest('id')->limit(300)->get();

        $since = isset($f['days']) ? WorkspaceDay::daysAgo((int) $f['days']) : null;
        $stats = $this->stats->for($links->pluck('id')->all(), $since);
        $breakdown = app(LinkBreakdown::class)->for($links->pluck('id')->all(), $since);
        $rows = $links->map(fn (TrackingLink $l) => (new TrackingLinkResource($l))->resolve() + ['stats' => $stats[$l->id] + $breakdown[$l->id]])->values();

        return ApiResponse::success([
            'links' => $rows,
            'campaigns' => app(CampaignLinkBoard::class)->build($rows->all()),
            'channels' => TrackingLink::CHANNELS,
            'destination_types' => DestinationGuard::TYPES,
        ]);
    }

    /** How customers arrived by level (QR, link, form, platform, marked, direct, unknown) and how well the marks arrive. */
    public function entry(Request $request, EntryLevels $levels)
    {
        $this->authorize('viewAny', TrackingLink::class);

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);

        return ApiResponse::success(['range' => ['days' => $days]] + $levels->for(WorkspaceDay::daysAgo($days - 1), WorkspaceDay::end()));
    }

    /**
     * The links centre in one read: this period against the one before, the funnel, the unknown, and a small trend per link
     * (keyed by link uuid). Money only for those who may see money.
     */
    public function centre(Request $request, LinkCentre $centre)
    {
        $this->authorize('viewAny', TrackingLink::class);

        $f = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365'], 'channel' => ['nullable', Rule::in(TrackingLink::CHANNELS)]]);
        $data = $centre->build((int) ($f['days'] ?? 30), Permissions::has($request->user(), 'revenue.view'), $f['channel'] ?? null);

        $uuids = TrackingLink::query()->pluck('uuid', 'id');
        $data['sparks'] = collect($data['sparks'])->mapWithKeys(fn ($v, $id) => [$uuids[$id] ?? $id => $v])->all();

        return ApiResponse::success($data);
    }

    public function show(string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->with(self::WITH)->firstOrFail();
        $this->authorize('view', $link);

        $recent = TrackingEvent::where('tracking_link_id', $link->id)->whereNotIn('event_type', ['redirect', 'filtered_click'])->latest('occurred_at')->latest('id')->limit(25)->get()
            ->map(fn (TrackingEvent $e) => [
                'type' => $e->event_type, 'at' => $e->occurred_at->toIso8601String(), 'device' => $e->device, 'browser' => $e->browser,
                'referrer' => $e->referrer, 'lead_id' => $e->lead_id ? $e->lead()->withoutGlobalScopes()->value('uuid') : null,
            ]);

        return ApiResponse::success([
            'link' => (new TrackingLinkResource($link))->resolve() + ['stats' => $this->stats->for([$link->id])[$link->id]],
            'recent' => $recent,
            // The two things a marketer copies: the link itself, and the script for a landing page.
            'embed' => [
                'link' => $link->url(),
                'script' => '<script src="'.rtrim((string) config('app.url'), '/').'/tracker/'.$link->token.'.js" defer></script>',
            ],
        ]);
    }

    /**
     * The link as a QR code, drawn as SVG: it prints at any size without going soft, and needs no
     * image library on the server. What it encodes is the short public link, so a code on a
     * billboard keeps working however the destination is edited later.
     */
    public function qr(Request $request, string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $link);

        $format = $request->query('format') === 'png' ? 'png' : 'svg';
        $file = 'qr-'.(Str::slug($link->name ?: $link->token) ?: $link->token).'.'.$format;
        $body = $format === 'png' ? QrCode::png($link->url(), (int) $request->query('size', 1024)) : QrCode::svg($link->url(), 320);

        return response($body, 200, array_filter([
            'Content-Type' => $format === 'png' ? 'image/png' : 'image/svg+xml',
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => $request->boolean('download') ? 'attachment; filename="'.$file.'"' : null,
        ]));
    }

    /**
     * What to add to an ad's link on each platform so the ad's campaign, ad set and ad reach the customer: the link's address and the
     * platform's own placeholders under our fixed keys. A placeholder the platform's documentation does not confirm is listed, not guessed.
     */
    public function macros(Request $request, string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $link);

        return ApiResponse::success(['url' => $link->url(), 'platforms' => array_map(
            fn (string $p) => AdMacros::template($p) + ['ad_url' => AdMacros::template($p)['params'] === null ? null : $link->url().'?'.AdMacros::template($p)['params']],
            AdMacros::platforms(),
        )]);
    }

    /** Everything this link did — the counts, the rates, the funnel, the trend — and whether it can be trusted. */
    public function analytics(Request $request, string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->with(self::WITH)->firstOrFail();
        $this->authorize('viewAnalytics', $link);

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);
        $from = WorkspaceDay::daysAgo($days - 1);
        $to = WorkspaceDay::end();

        $recent = TrackingEvent::where('tracking_link_id', $link->id)->whereNotIn('event_type', ['redirect', 'filtered_click'])->latest('occurred_at')->latest('id')->limit(20)->get()
            ->map(fn (TrackingEvent $e) => [
                'event' => EventType::from($e->event_type)->canonical(), 'at' => $e->occurred_at->toIso8601String(), 'device' => $e->device,
                'lead_id' => $e->lead_id ? $e->lead()->withoutGlobalScopes()->value('uuid') : null,
            ]);

        return ApiResponse::success([
            'link' => (new TrackingLinkResource($link))->resolve(),
            'range' => ['from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to), 'days' => $days],
            'analytics' => $this->analytics->forLinks([$link->id], $from, $to, Permissions::has($request->user(), 'revenue.view')),
            // The same length of time just before, so the drawer can say what moved. Counts only: no second trend.
            'previous' => $this->analytics->forLinks([$link->id], $from->copy()->subDays($days), $from->copy()->subSecond(), Permissions::has($request->user(), 'revenue.view'))['counts'],
            'health' => $this->health->for($link),
            'recent' => $recent,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', TrackingLink::class);

        // Held to some projects: a link belongs to one of them, or it would be nobody's they can see.
        abort_if($request->user()->isProjectScoped() && blank($request->input('project_id')), 422, 'Choose a project.');

        $data = $this->destination($this->validated($request), null, $request->user());
        $link = $this->links->create($data, $request->user()->id);
        $this->revisions->record($link, $request->user()->id, [], ['name' => $link->name, 'destination_type' => $link->destination_type, 'destination_url' => $link->destination_url, 'channel' => $link->channel], null, 'created');
        $this->audit->log('tracking_link.created', $request->user(), $link, ['after' => ['name' => $link->name, 'channel' => $link->channel, 'token' => $link->token]]);

        return ApiResponse::created(['link' => new TrackingLinkResource($link->load(self::WITH))]);
    }

    public function update(Request $request, string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $link);

        $watched = ['name', 'channel', 'project_id', 'campaign_id', 'ad_id', 'creative_id', 'is_active', 'destination_type', 'destination_url', 'landing_form_id', 'mode', 'wa_number', 'wa_text', 'link_source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
        $before = $link->only($watched);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:200']])['reason'] ?? null;
        $data = $this->destination($this->validated($request, partial: true), $link, $request->user());

        // The project a link credits is the one thing an edit may not move once it has earned anything: that would re-credit the past.
        if (array_key_exists('project_id', $data) && $data['project_id'] !== $link->project_id && TrackingEvent::where('tracking_link_id', $link->id)->exists()) {
            abort(422, 'A link that has already been used cannot move to another project. Make a new link.');
        }

        $link->update($data);
        $this->revisions->record($link, $request->user()->id, $before, $link->only($watched), $reason);
        $this->audit->log('tracking_link.updated', $request->user(), $link, ['before' => $before, 'after' => $link->only(array_keys($before))]);

        return ApiResponse::success(['link' => new TrackingLinkResource($link->refresh()->load(self::WITH))]);
    }

    /** What was changed on a link, newest first. */
    public function revisions(string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $link);

        $rows = TrackingLinkRevision::where('tracking_link_id', $link->id)->with('user:id,uuid,name')->orderByDesc('id')->limit(50)->get()
            ->map(fn (TrackingLinkRevision $r) => ['id' => $r->id, 'revision' => $r->revision, 'action' => $r->action, 'at' => $r->created_at->toIso8601String(), 'by' => $r->user?->name, 'reason' => $r->reason, 'changes' => $r->changes]);

        return ApiResponse::success(['revisions' => $rows, 'revision' => $link->revision]);
    }

    /** Open the final address once before anything is saved: nothing is stored, nothing is followed. */
    public function previewTest(Request $request, LinkDestinationCheck $check)
    {
        $this->authorize('create', TrackingLink::class);

        $f = $request->validate([
            'url' => ['required', 'string', 'max:2000'],
            'params' => ['nullable', 'array', 'max:20'],
            'params.*' => ['nullable', 'string', 'max:200'],
        ]);

        return ApiResponse::success(['check' => $check->run($f['url'], $f['params'] ?? [])]);
    }

    /**
     * The safe test: where the link goes right now, and a way to open it that is not counted. Nothing is fetched from
     * here — a server that follows addresses a person typed is a server that can be pointed inward.
     */
    public function test(string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $link);

        $resolved = $this->links->destination($link, '', null, []);
        $allowed = $this->guard->allowsRedirect($link, $resolved);

        return ApiResponse::success(['test' => [
            'live' => $link->isLive(), 'allowed' => $allowed, 'type' => $link->destination_type,
            'host' => parse_url($resolved, PHP_URL_HOST) ?: parse_url($resolved, PHP_URL_SCHEME),
            'resolved_url' => $allowed ? $resolved : null,
            'open_url' => $link->isLive() && $allowed ? $link->url().'?mt_test='.TestToken::for($link->token) : null,
        ]]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $link = TrackingLink::where('uuid', $uuid)->firstOrFail();
        $this->authorize('delete', $link);

        $this->audit->log('tracking_link.deleted', $request->user(), $link, ['before' => ['name' => $link->name, 'token' => $link->token]]);
        // Soft-deleted: the events it produced and the leads it brought keep their credit.
        $link->delete();

        return ApiResponse::success(null, 'Link deleted.');
    }

    /** @return array<string,mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$req, 'string', 'max:160'],
            'kind' => ['sometimes', Rule::in(TrackingLink::KINDS)],
            'mode' => ['sometimes', Rule::in(TrackingLink::MODES)],
            'landing_form_id' => ['nullable', 'uuid'],
            'custom_params' => ['nullable', 'array', 'max:12'],
            'custom_params.*' => ['nullable', 'string', 'max:200'],
            'channel' => ['sometimes', Rule::in(TrackingLink::CHANNELS)],
            'project_id' => ['nullable', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
            'campaign_id' => ['nullable', 'uuid'],
            'ad_id' => ['nullable', 'uuid'],
            'creative_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'partner_id' => ['nullable', 'uuid'],
            'placement' => ['nullable', Rule::in(TrackingLink::PLACEMENTS)],
            'landing_page' => ['nullable', 'string', 'max:160'],
            'branch' => ['nullable', 'string', 'max:120'],
            'destination_type' => ['sometimes', Rule::in(DestinationGuard::TYPES)],
            'destination_url' => ['nullable', 'string', 'max:2000', 'regex:#^https?://#i'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'whatsapp_text' => ['nullable', 'string', 'max:240'],
            'link_source' => ['nullable', 'array'],
            'link_source.platform' => ['nullable', 'string', 'max:40'],
            'link_source.account' => ['nullable', 'string', 'max:160'],
            'link_source.campaign' => ['nullable', 'string', 'max:160'],
            'link_source.adset' => ['nullable', 'string', 'max:160'],
            'link_source.ad' => ['nullable', 'string', 'max:160'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date'],
        ]);

        // uuid → id, each looked up inside the workspace: another workspace's id is simply not there.
        foreach (['project_id' => Project::class, 'property_id' => Property::class, 'campaign_id' => Campaign::class, 'ad_id' => Ad::class, 'creative_id' => Creative::class, 'user_id' => User::class, 'partner_id' => Partner::class, 'landing_form_id' => LandingForm::class] as $key => $model) {
            if (array_key_exists($key, $data)) {
                // Users are the one model no scope guards: this workspace's only, or another's salesperson could be named.
                $lookup = $model === User::class ? User::query()->inWorkspace($request->user()->tenant_id) : $model::query();
                $data[$key] = blank($data[$key]) ? null : $lookup->where('uuid', $data[$key])->value('id');
                abort_if($data[$key] === null && filled($request->input($key)), 404, 'Resource not found.');
            }
        }

        if (isset($data['expires_at'])) {
            $data['expires_at'] = Carbon::parse($data['expires_at']);
        }

        return $data;
    }

    /**
     * Turns what the marketer chose into what the link stores: the destination type decides where the address comes
     * from, and only these four ways exist. A WhatsApp chat is built here from a number; a page or form is ours; a web
     * address must be on a host the workspace approved. The source the marketer declares is kept as a declaration.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function destination(array $data, ?TrackingLink $link, User $user): array
    {
        $has = fn (string $k) => array_key_exists($k, $data);

        if ($has('link_source')) {
            $source = array_filter((array) $data['link_source'], fn ($v) => filled($v));
            $data['link_source'] = $source === [] ? null : $source + ['declared_by' => $user->id, 'declared_at' => now()->toIso8601String()];
        }

        $type = $data['destination_type'] ?? $link?->destination_type;

        // A link sent with an address and no type is a web link: it is checked like one.
        if ($type === null && ($has('destination_url') || $link === null && ! $has('landing_form_id') && ! $has('whatsapp_number')) && filled($data['destination_url'] ?? $link?->destination_url)) {
            $type = 'web';
        }

        if ($type === null || ($link !== null && ! $has('destination_type') && ! $has('destination_url') && ! $has('whatsapp_number') && ! $has('whatsapp_text') && ! $has('landing_form_id'))) {
            unset($data['whatsapp_number'], $data['whatsapp_text']);

            return $data;
        }

        $data['destination_type'] = $type;

        switch ($type) {
            case 'whatsapp':
                $number = $this->guard->whatsappNumber((string) ($data['whatsapp_number'] ?? ($link?->wa_number ? '+'.$link->wa_number : '')));
                $ref = $link?->wa_ref ?? $this->guard->newRef();
                $text = array_key_exists('whatsapp_text', $data) ? $data['whatsapp_text'] : $link?->wa_text;
                $data['mode'] = 'redirect';
                $data['wa_number'] = $number;
                $data['wa_text'] = $text;
                $data['wa_ref'] = $ref;
                $data['landing_form_id'] = null;
                $data['destination_url'] = $this->guard->whatsappUrl($number, $text, $ref);
                break;

            case 'landing_page':
            case 'form':
                $formId = $has('landing_form_id') ? $data['landing_form_id'] : $link?->landing_form_id;
                abort_if($formId === null, 422, 'Choose a page or form.');
                $data['landing_form_id'] = $formId;
                $data['mode'] = 'landing';
                $data['destination_url'] = null;
                break;

            default:   // web
                $data['mode'] = 'redirect';
                $data['landing_form_id'] = null;
                $data['destination_url'] = $this->guard->web((string) ($data['destination_url'] ?? $link?->destination_url ?? ''));
        }

        unset($data['whatsapp_number'], $data['whatsapp_text']);

        return $data;
    }
}
