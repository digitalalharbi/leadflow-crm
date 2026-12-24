<?php

namespace App\Domain\Messaging;

/**
 * Why a message or an automated step did not reach a customer, in a handful of groups a person can act on.
 *
 * Failures are stored as the provider or the sender worded them (a code and a sentence), in two languages. Reading
 * them as one pile hides the only thing that matters: whose move it is. A mailbox password that expired is the
 * platform owner's; an unconnected WhatsApp number or a project with no files is the workspace admin's; an invalid
 * number is the rep's; a customer who opted out is not a failure at all.
 *
 * The grouping is read when asked, from the stored words, so it also explains history written before it existed.
 * First matching group wins, so the order is part of the contract.
 */
final class FailureReasons
{
    /** Fixed by the company's own set-up; nothing about the customer or the provider is wrong. */
    public const SETUP = 'setup';

    /** The customer's choice. Respected, never retried, never counted against delivery. */
    public const CONSENT = 'consent';

    /** The message really did not arrive. */
    public const DELIVERY = 'delivery';

    public const OTHER = 'other';

    /**
     * group => [kind, actor, LIKE fragments]. Actors: owner (the platform's operator), admin (the workspace's),
     * rep (whoever works the lead), none.
     *
     * @var array<string,array{0:string,1:string,2:list<string>}>
     */
    private const GROUPS = [
        'mail_credentials' => [self::SETUP, 'owner', ['%authenticat%', '%smtp auth%', '%535%', '%username and password not accepted%', '%login denied%', '%bad credentials%']],
        'whatsapp_not_connected' => [self::SETUP, 'admin', ['%whatsapp is not connected%', '%not connected for this workspace%', '%wsla rejected%', '%access token%', '%131005%']],
        'no_project_files' => [self::SETUP, 'admin', ['%لا توجد ملفات لمشروع%', '%no files for%', '%ملفات المشروع كلها%', '%no_files_for_this_lead%']],
        'template_not_approved' => [self::SETUP, 'admin', ['%no approved template%', '%not approved%', '%132001%', '%132012%']],
        'opted_out' => [self::CONSENT, 'none', ['%asked not to receive%', '%opted out%', '%unsubscribed%', '%suppress%', '%can no longer be emailed%', '%opted_out%']],
        'window_closed' => [self::DELIVERY, 'admin', ['%24-hour window%', '%131047%', '%outside whatsapp%', '%re-engagement%']],
        'invalid_number' => [self::DELIVERY, 'rep', ['%not on whatsapp%', '%131026%', '%no usable phone%', '%not a valid%', '%invalid%', '%لا رقم%', '%bounced%', '%no email address%', '%mailbox%', '%user unknown%', '%does not exist%', '%550%']],
        'rate_limited' => [self::DELIVERY, 'none', ['%too many%', '%rate limit%', '%130429%', '%429%']],
        'provider_error' => [self::DELIVERY, 'none', ['%api error%', '%timed out%', '%timeout%', '%unavailable%', '%transport_error%', '%unknown_outcome%', '%delivery failed%', '%gave_up%', '%rejected%', '%500%', '%502%', '%503%', '%131000%']],
    ];

    /** @return list<string> */
    public static function groups(): array
    {
        return [...array_keys(self::GROUPS), self::OTHER];
    }

    public static function kindOf(string $group): string
    {
        return self::GROUPS[$group][0] ?? self::DELIVERY;
    }

    /**
     * Whose move it is. A rejected mailbox login belongs to the platform owner unless the workspace brought its own
     * mail server, in which case it is the workspace admin's to fix.
     */
    public static function actorOf(string $group, bool $workspaceHasOwnMail = false): string
    {
        $actor = self::GROUPS[$group][1] ?? 'none';

        return $group === 'mail_credentials' && $workspaceHasOwnMail ? 'admin' : $actor;
    }

    /** @return array{group:string, kind:string, actor:string} */
    public static function classify(?string $code, ?string $reason, bool $workspaceHasOwnMail = false): array
    {
        $text = mb_strtolower(trim(($code ?? '').' '.($reason ?? '')));

        foreach (self::GROUPS as $group => [$kind, , $fragments]) {
            foreach ($fragments as $fragment) {
                if (str_contains($text, mb_strtolower(trim($fragment, '%')))) {
                    return ['group' => $group, 'kind' => $kind, 'actor' => self::actorOf($group, $workspaceHasOwnMail)];
                }
            }
        }

        return ['group' => self::OTHER, 'kind' => self::DELIVERY, 'actor' => 'none'];
    }

    /**
     * The same grouping as a SQL CASE over text columns, for counting in the database. The fragments are constants
     * of this class, never input.
     *
     * @param  list<string>  $columns  already-qualified column names
     */
    public static function sqlCase(array $columns): string
    {
        $parts = array_map(fn (string $c) => "coalesce($c::text, '')", $columns);
        $haystack = "lower(concat_ws(' ', ".implode(', ', $parts).'))';
        $branches = [];

        foreach (self::GROUPS as $group => [, , $fragments]) {
            $array = implode(', ', array_map(fn (string $f) => "'".str_replace("'", "''", mb_strtolower($f))."'", $fragments));
            $branches[] = "WHEN $haystack LIKE ANY (ARRAY[$array]) THEN '$group'";
        }

        return 'CASE '.implode(' ', $branches)." ELSE '".self::OTHER."' END";
    }
}
