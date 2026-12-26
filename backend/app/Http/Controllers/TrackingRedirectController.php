<?php

namespace App\Http\Controllers;

use App\Domain\Tracking\AdMacros;
use App\Domain\Tracking\Attribution;
use App\Domain\Tracking\ClickIds;
use App\Domain\Tracking\DestinationGuard;
use App\Domain\Tracking\EventRecorder;
use App\Domain\Tracking\EventType;
use App\Domain\Tracking\RequestFilter;
use App\Domain\Tracking\Sessions;
use App\Domain\Tracking\TestToken;
use App\Domain\Tracking\TrackingLinks;
use App\Domain\Tracking\Visitor;
use App\Models\Tenant;
use App\Models\TrackingLink;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `/t/{token}` — the link that knows what it is for.
 *
 * Public, because it is printed on a billboard and pasted into an ad; what stands in for
 * authentication is that the token is short, random and worth nothing on its own. It records the
 * click and sends the visitor on in one redirect, and a failure to record must never stop the
 * redirect: somebody who tapped a link should arrive wherever the tracking tables are.
 *
 * The click starts (or continues) a session, keeps every platform click id it arrived with, and
 * hands the visitor and the session on — to an address of the workspace's, or to a landing page of ours.
 */
class TrackingRedirectController extends Controller
{
    /** A second tap on the same link by the same browser inside this many seconds is a double tap, not a second person. */
    private const REPEAT_SECONDS = 8;

    public function __construct(private TenantContext $context, private TrackingLinks $links, private EventRecorder $events, private Sessions $sessions, private DestinationGuard $guard) {}

    public function __invoke(Request $request, string $token)
    {
        $link = $this->context->withoutScope(fn () => TrackingLink::withoutGlobalScopes()->where('token', $token)->first());

        abort_if($link === null || ! $link->isLive(), 404);

        $kind = RequestFilter::classify($request);
        $private = RequestFilter::declinesTracking($request);
        $test = TestToken::valid($token, (string) $request->query('mt_test'));

        // A person who asked not to be followed is counted as a click and nothing more: no id, no cookie, no address hash.
        $visitor = $private || $kind !== null ? null : (Visitor::clean($request->query('mt_vid')) ?? Visitor::clean($request->cookie(Visitor::COOKIE)) ?? Visitor::newId());
        $sessionId = $visitor === null ? null : (Sessions::clean($request->query('mt_sid')) ?? Sessions::clean($request->cookie(Sessions::COOKIE)));
        $clickIds = $private ? [] : ClickIds::from($request->query());

        $probe = $this->links->destination($link, $visitor ?? '', $sessionId, $clickIds);

        // The address is checked again now, not only when it was saved: nothing unapproved or inward-pointing is ever redirected to.
        abort_unless($this->guard->allowsRedirect($link, $probe), 404);

        if (! $test) {
            $sessionId = $this->record($request, $link, $visitor, $sessionId, $clickIds, $kind, $private, $probe) ?? $sessionId;
        }

        // The session a click started goes on to the page, so what the page reports belongs to the same visit.
        $response = redirect()->away($this->links->destination($link, $visitor ?? '', $sessionId, $clickIds));

        if ($visitor !== null && ! $test) {
            $secure = $request->isSecure();
            $response->withCookie(Cookie::make(Visitor::COOKIE, $visitor, 60 * 24 * 365, '/', null, $secure, false, false, 'Lax'))
                ->withCookie(Cookie::make(Sessions::COOKIE, $sessionId ?? Sessions::newId(), 60 * 24, '/', null, $secure, false, false, 'Lax'));
        }

        // A redirect is not a page: a robot or a cache must never keep one and send the next person where it was sent.
        return $response->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    /** @return string|null the session the click belongs to */
    private function record(Request $request, TrackingLink $link, ?string $visitor, ?string $sessionId, array $clickIds, ?string $kind, bool $private, string $destination): ?string
    {
        try {
            $tenant = Tenant::withoutGlobalScopes()->findOrFail($link->tenant_id);

            return $this->context->withTenant($tenant, function () use ($request, $link, $visitor, $sessionId, $clickIds, $kind, $private, $destination) {
                $ip = $private ? null : Visitor::ipHash($request->ip());

                // Somebody hammering one link from one address: sent on, but not written down again and again.
                if (RateLimiter::tooManyAttempts("tl:{$link->id}:".hash('xxh3', (string) $request->ip()), 40)) {
                    return null;
                }

                RateLimiter::hit("tl:{$link->id}:".hash('xxh3', (string) $request->ip()), 60);

                $reason = $kind ?? (Cache::add('tl-click:'.$link->id.':'.($visitor ?? hash('xxh3', (string) $request->ip())), 1, self::REPEAT_SECONDS) ? null : 'repeat');

                if ($reason !== null) {
                    // Seen, not counted, and said why. One row per reason, link and minute: a robot swarm is one line, not a table.
                    $this->events->record(EventType::FilteredClick, [
                        'tracking_link_id' => $link->id, 'project_id' => $link->project_id, 'campaign_id' => $link->campaign_id,
                        'platform' => Attribution::platformOf($link->channel), 'meta' => ['reason' => $reason, 'rev' => $link->revision],
                        'dedupe_key' => "f:{$reason}:{$link->id}:".now()->format('YmdHi'),
                    ]);

                    return null;
                }

                $agent = Visitor::agent($request->userAgent());
                $utm = array_filter([
                    'utm_source' => $link->utm_source, 'utm_medium' => $link->utm_medium, 'utm_campaign' => $link->utm_campaign,
                    'utm_term' => $link->utm_term, 'utm_content' => $link->utm_content,
                ]);

                $session = $visitor === null ? null : $this->sessions->touch($visitor, $sessionId, $link, [
                    'click_ids' => $clickIds, 'utm' => $utm, 'landing_url' => $request->fullUrl(), 'referrer' => $request->headers->get('referer'),
                    'ip_hash' => $ip,
                ] + $agent);

                $common = [
                    'tracking_link_id' => $link->id, 'visitor_id' => $visitor, 'session_id' => $session?->session_id,
                    'project_id' => $link->project_id, 'property_id' => $link->property_id, 'campaign_id' => $link->campaign_id,
                    'platform' => Attribution::platformOf($link->channel), 'consent' => $private ? 'denied' : null,
                ];

                // Frozen here: the UTM set and the click ids are what the link said and what arrived at THIS moment.
                $this->events->record($this->links->clickEvent($link), $common + [
                    'url' => $request->fullUrl(), 'referrer' => $request->headers->get('referer'),
                    'utm_source' => $link->utm_source, 'utm_medium' => $link->utm_medium, 'utm_campaign' => $link->utm_campaign,
                    'utm_term' => $link->utm_term, 'utm_content' => $link->utm_content,
                    'click_id' => ClickIds::primary($clickIds), 'ip_hash' => $ip,
                    // A click on the link itself — whatever it opens (a page, a chat, a call) — is a click on the link.
                    'meta' => ['via' => 'link', 'rev' => $link->revision, 'dest' => $link->destination_type] + ($private || ($ad = AdMacros::fromQuery($request->query())) === [] ? [] : ['ad' => $ad]),
                ] + $agent);

                // The server's own beat: where the person was sent. Not a click, not a visit — it carries no `via`, so no count reads it as one.
                $this->events->record(EventType::Redirect, $common + [
                    'meta' => ['stage' => 'redirect', 'to' => (string) parse_url($destination, PHP_URL_HOST) ?: parse_url($destination, PHP_URL_SCHEME), 'rev' => $link->revision],
                ]);

                return $session?->session_id;
            });
        } catch (\Throwable $e) {
            Log::warning('tracking_click_failed', ['link' => $link->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
