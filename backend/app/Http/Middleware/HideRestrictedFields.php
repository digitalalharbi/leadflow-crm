<?php

namespace App\Http\Middleware;

use App\Domain\Access\Permissions;
use App\Enums\Role;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes out of a response what the person may not have — whichever endpoint it came from.
 *
 * A role without `contacts.view` never receives a phone number, an email address or a WhatsApp
 * number; one without `spend.view` never receives what the ads cost; one without `revenue.view`
 * never receives what the sales brought. Done once, on the way out, by key name — so a new
 * endpoint that happens to include a phone number cannot leak it to a client viewer by being new.
 * The specialised roles are scrubbed by what their table withholds; a long-standing role only by
 * what its workspace took away.
 */
class HideRestrictedFields
{
    /** @var array<string,list<string>> */
    private const KEYS = [
        'contacts' => ['phone', 'phone_normalized', 'whatsapp', 'lead_phone', 'email', 'lead_email'],
        'spend' => ['spend_minor', 'profit', 'per_appointment', 'per_reservation', 'spend', 'spend_source', 'cpl', 'cpql', 'cpa', 'cac', 'roas', 'daily_budget', 'cost', 'cost_per_appointment', 'cost_per_interested', 'cost_per_visit', 'cost_per_reservation', 'costPer', 'budget_spent'],
        'revenue' => ['revenue_minor', 'profit', 'revenue', 'revenue_today', 'commission', 'revenue_per_lead', 'deal_value', 'deal_value_minor', 'amount', 'won_value', 'deal_value_total', 'deal_value_unpriced', 'expected_value', 'expected_value_minor', 'weighted_value', 'pipeline_value', 'ledger', 'commission_fixed', 'commission_fixed_minor', 'commission_payments'],
    ];

    /** Lead screens: where a number or an address typed into free text would otherwise still get through. */
    private const LEAD_PATHS = ['leads', 'leads/*', 'work/*', 'appointments', 'appointments/*', 'follow-ups', 'follow-ups/*', 'pipeline', 'search', 'inbox', 'inbox/*', 'reservations', 'reservations/*', 'visits', 'visits/*', 'notifications', 'notifications/*', 'mcp', 'agents/*', 'agent-reports', 'agent-reports/*'];

    /** Work screens that carry a person's words outside the lead screens: the same blanking of a typed number or address. */
    private const WORK_PATHS = ['tasks', 'tasks/*', 'my-day', 'my-day/*', 'dashboard', 'dashboard/*'];

    /** What marketing does not need to know about a person: their own words, what was noted about them, who they are. */
    private const PERSONAL = ['nationality', 'consent_note', 'lost_note', 'qualification_note', 'custom_fields', 'answers', 'body', 'subject', 'note', 'notes', 'transcript', 'preview', 'last_message'];

    /** Journey entries whose detail is marketing data; the detail of every other kind is the person's own. */
    private const MARKETING_KINDS = ['source', 'stage', 'score', 'revenue', 'automation'];

    /** Activity types whose wording is marketing data; any other activity's text is what was said or noted about the person. */
    private const MARKETING_ACTIVITIES = ['created', 'score_changed', 'temperature_changed'];

    /** Every screen that carries what was said to, by or about one person: the marketing manager reads none of those words. */
    private const MARKETING_PATHS = ['leads', 'leads/*', 'inbox', 'inbox/*', 'email-messages', 'email-messages/*', 'communications/*', 'tasks', 'tasks/*', 'my-day', 'my-day/*', 'follow-ups', 'follow-ups/*', 'appointments', 'appointments/*', 'visits', 'visits/*', 'reservations', 'reservations/*', 'search'];

    private const EMAIL = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u';

    private const PHONE = '/(?<![A-Za-z0-9\-])(?:(?:\+|00)?966[\s\-]?|0|٠)?[5٥](?:[\s\-]?[0-9٠-٩]){8}(?![A-Za-z0-9\-])/u';

    /** The keys that carry a way to reach a person, for the places that build an answer without passing this middleware. @return list<string> */
    public static function contactKeys(): array
    {
        return self::KEYS['contacts'];
    }

    /** The text with any phone number or email address in it blanked. */
    public static function redact(?string $text): ?string
    {
        return $text === null ? null : preg_replace([self::EMAIL, self::PHONE], '•••', $text);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user === null || ! $response instanceof JsonResponse || str_starts_with($request->path(), 'api/v1/auth/')) {
            return $response;
        }

        $hidden = Permissions::hiddenData($user);
        $keys = array_merge([], ...array_map(fn (string $kind) => self::KEYS[$kind], $hidden), ...$this->elementKeys($request, $user));

        $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');
        $redact = in_array('contacts', $hidden, true) && (Str::is(self::LEAD_PATHS, $path) || Str::is(self::WORK_PATHS, $path));
        $marketing = $user->role === Role::MarketingManager && Str::is(self::MARKETING_PATHS, $path);

        if ($keys === [] && ! $redact && ! $marketing) {
            return $response;
        }

        $response->setData($this->scrub($response->getData(true), array_flip($keys), $redact, $marketing));

        return $response;
    }

    /**
     * The keys of the elements this person has switched off, for the path asked — hiding a field in
     * the interface is the API's act too.
     *
     * @return list<list<string>>
     */
    private function elementKeys(Request $request, User $user): array
    {
        $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');
        $out = [];

        foreach (Permissions::hiddenElements($user) as $key) {
            $scrub = Permissions::element($key)['scrub'] ?? null;

            if ($scrub && Str::is($scrub['paths'] ?? [], $path)) {
                $out[] = $scrub['keys'];
            }
        }

        return $out;
    }

    /** @param  array<string,int>  $drop */
    private function scrub(mixed $value, array $drop, bool $redact, bool $marketing): mixed
    {
        if (is_string($value)) {
            return $redact ? self::redact($value) : $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($marketing && isset($value['kind'], $value['detail']) && ! in_array($value['kind'], self::MARKETING_KINDS, true)) {
            $value['detail'] = null;
        }

        // A journey entry from the activity log carries free text even under a marketing kind: a lost note is a 'stage'.
        if ($marketing && isset($value['kind'], $value['detail'], $value['type']) && ! in_array($value['type'], self::MARKETING_ACTIVITIES, true)
            && ! ($value['type'] === 'won' && Str::endsWith($value['detail'], ' ر.س'))) {
            $value['detail'] = null;
        }

        // The lead page's own activity list carries the same words under other keys.
        if ($marketing && isset($value['type']) && array_key_exists('description', $value) && array_key_exists('meta', $value)
            && ! in_array($value['type'], self::MARKETING_ACTIVITIES, true)) {
            $value['description'] = null;
            $value['meta'] = null;
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && isset($drop[$key])) {
                continue;
            }

            // Emptied, not removed: the screen still finds the field it expects.
            if ($marketing && is_string($key) && in_array($key, self::PERSONAL, true)) {
                $out[$key] = is_array($item) ? [] : null;

                continue;
            }

            $out[$key] = $this->scrub($item, $drop, $redact, $marketing);
        }

        return $out;
    }
}
