<?php

namespace App\Domain\Tracking;

use Illuminate\Http\Request;

/**
 * Is this request a person tapping a link — or a robot, a preview or a browser's guess?
 *
 * Counting them would inflate every click rate and teach an ad platform that robots convert. They are still sent on
 * (a link preview must not break the link) and still written down as filtered hits, with the reason, so "why is my
 * count lower than the platform's" has an answer.
 *
 * What it deliberately does not do: fingerprint anything. It reads the user agent and the standard preload headers a
 * browser volunteers, nothing else.
 */
class RequestFilter
{
    /** Robots and link-preview fetchers. In-app browsers of the ad platforms are people and are NOT here. */
    private const BOTS = '~(bot\b|bot/|crawler|spider|slurp|facebookexternalhit|facebot|whatsapp/|telegrambot|slackbot|twitterbot|linkedinbot|embedly|skypeuripreview|snap url preview|bytespider|adsbot|mediapartners|google-read-aloud|storebot|headlesschrome|phantomjs|python-requests|python-urllib|curl/|wget/|libwww|go-http-client|java/|okhttp/[0-9.]+$|axios|node-fetch|postmanruntime|monitor|uptime|pingdom|lighthouse|gtmetrix|preview)~i';

    /** @return string|null  prefetch · preview · bot — or null for a person */
    public static function classify(Request $request): ?string
    {
        $purpose = strtolower((string) ($request->headers->get('sec-purpose') ?: $request->headers->get('purpose') ?: $request->headers->get('x-purpose') ?: $request->headers->get('x-moz')));

        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) {
            return 'prefetch';
        }

        if (str_contains($purpose, 'preview')) {
            return 'preview';
        }

        if ($request->isMethod('HEAD')) {
            return 'bot';
        }

        $agent = trim((string) $request->userAgent());

        return $agent === '' || preg_match(self::BOTS, $agent) === 1 ? 'bot' : null;
    }

    /** The visitor asked not to be followed (Global Privacy Control or Do Not Track): the click counts, the person is not stored. */
    public static function declinesTracking(Request $request): bool
    {
        return $request->headers->get('sec-gpc') === '1' || $request->headers->get('dnt') === '1';
    }
}
