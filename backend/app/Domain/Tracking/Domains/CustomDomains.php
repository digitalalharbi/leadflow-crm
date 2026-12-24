<?php

namespace App\Domain\Tracking\Domains;

use App\Domain\Mail\DnsLookup;
use App\Models\LandingDomain;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proof that a workspace owns a hostname: a TXT record `mohtam-verify=<token>` at `_mohtam-verify.<hostname>`.
 *
 * That is the whole of what this does. Whether a visitor can reach a page on that name — routing to us, a certificate — is outside the
 * product today, so a verified name reports `BLOCKED_EXTERNAL` for its service and is never described as live.
 */
class CustomDomains
{
    public const SERVICE = 'BLOCKED_EXTERNAL';

    /** What may not be claimed: our own names, and names that are not the public internet's. */
    private const RESERVED_TAILS = ['localhost', 'local', 'internal', 'lan', 'home', 'corp', 'intranet', 'test', 'example', 'invalid', 'onion'];

    public function __construct(private DnsLookup $dns) {}

    /** @return array{hostname:?string, problem:?string} */
    public static function normalize(string $input): array
    {
        $host = strtolower(trim($input));
        $host = preg_replace('#^https?://#', '', $host) ?? $host;
        $host = rtrim(explode('/', $host, 2)[0], '.');

        if ($host === '' || strlen($host) > 253 || str_contains($host, ':') || str_contains($host, '*')) {
            return ['hostname' => null, 'problem' => 'invalid'];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) || ! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host)) {
            return ['hostname' => null, 'problem' => 'invalid'];
        }

        $tail = substr($host, (int) strrpos($host, '.') + 1);

        if (in_array($tail, self::RESERVED_TAILS, true)) {
            return ['hostname' => null, 'problem' => 'reserved'];
        }

        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if ($own !== '' && ($host === $own || str_ends_with($host, '.'.$own) || str_ends_with($own, '.'.$host))) {
            return ['hostname' => null, 'problem' => 'platform'];
        }

        return ['hostname' => $host, 'problem' => null];
    }

    public function claim(string $hostname, ?int $formId, ?int $by): LandingDomain
    {
        return LandingDomain::create(['hostname' => $hostname, 'landing_form_id' => $formId, 'verification_token' => Str::lower(Str::random(40)), 'status' => 'pending', 'created_by' => $by]);
    }

    /**
     * Ask public DNS and write down what it said. A name that is already held verified by another workspace is refused: a record is proof
     * of control of the NAME, and only one workspace holds a name at a time.
     *
     * @return array{result:string, domain:LandingDomain}
     */
    public function check(LandingDomain $domain): array
    {
        $answers = ($this->dns)($domain->recordName(), DNS_TXT);
        $values = array_map(fn ($r) => trim((string) ($r['txt'] ?? implode('', (array) ($r['entries'] ?? [])))), $answers);
        $found = collect($values)->contains(fn (string $v) => hash_equals($domain->recordValue(), $v));

        $result = $found ? 'ok' : ($values === [] ? 'no_record' : 'mismatch');
        $update = ['last_checked_at' => now(), 'last_result' => $result, 'check_count' => DB::raw('check_count + 1')];

        if ($found) {
            try {
                DB::transaction(fn () => $domain->forceFill($update + ['status' => 'verified', 'verified_at' => $domain->verified_at ?? now()])->save());
            } catch (QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    // The failed save left the model holding what it tried to write: put it back to what is stored first.
                    $domain->refresh();
                    $domain->forceFill(['last_checked_at' => now(), 'last_result' => 'taken'])->save();

                    return ['result' => 'taken', 'domain' => $domain->refresh()];
                }

                throw $e;
            }
        } else {
            // A name that WAS proven and no longer carries its record has lapsed — said so, never left looking verified.
            $domain->forceFill($update + ['status' => $domain->status === 'verified' ? 'lapsed' : $domain->status])->save();
        }

        return ['result' => $result, 'domain' => $domain->refresh()];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '23505';
    }
}
