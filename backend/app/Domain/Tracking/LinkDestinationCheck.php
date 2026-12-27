<?php

namespace App\Domain\Tracking;

use Illuminate\Support\Facades\Http;

/**
 * Open the link's final address once, before it is saved, and say what happened.
 *
 * The address is one a person typed, so the server is careful on their behalf: https only, a public host only, every address the
 * name resolves to must be public (a name that points inward is refused), the connection is pinned to the address that was checked
 * (so the name cannot change its answer between the check and the fetch), no redirect is followed, the wait is short, and the body is
 * never read — the status line is the answer. A redirect is reported with where it points, never followed.
 *
 * The UTM the person set are put on the address exactly as a click would carry them, and the check says whether they are on it.
 */
class LinkDestinationCheck
{
    public const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /**
     * @param  array<string,string|null>  $params  utm_* and any custom parameter the link adds
     * @return array<string,mixed>
     */
    public function run(string $url, array $params = []): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        $final = $this->withParams($url, $params);
        $out = ['final_url' => $final, 'host' => null, 'status' => null, 'redirect_to' => null, 'checks' => ['https' => false, 'public_host' => false, 'resolved' => false, 'reachable' => false, 'utm' => false], 'ok' => false, 'reason' => null];

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            $out['reason'] = 'invalid';

            return $out;
        }

        return $this->check($out, $parts, $final, $params);
    }

    /** @param  array<string,mixed>  $out */
    private function check(array $out, array $parts, string $final, array $params): array
    {
        $host = strtolower((string) $parts['host']);
        $out['host'] = $host;
        $out['checks']['https'] = strtolower((string) $parts['scheme']) === 'https';
        $out['checks']['utm'] = $this->carries($final, $params);

        if (! $out['checks']['https']) {
            $out['reason'] = 'https_only';

            return $out;
        }

        $out['checks']['public_host'] = DestinationGuard::hostIsPublic($host);

        if (! $out['checks']['public_host']) {
            $out['reason'] = 'not_public';

            return $out;
        }

        $addresses = $this->resolve($host);
        $out['checks']['resolved'] = $addresses !== [];

        if ($addresses === []) {
            $out['reason'] = 'unresolved';

            return $out;
        }

        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                $out['checks']['public_host'] = false;
                $out['reason'] = 'not_public';

                return $out;
            }
        }

        $port = (int) ($parts['port'] ?? 443);

        try {
            $response = Http::withoutRedirecting()->timeout(4)->connectTimeout(3)->withHeaders(['User-Agent' => 'MohtamLinkCheck/1'])
                ->withOptions(['stream' => true, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$addresses[0]}"]]])->get($final);
        } catch (\Throwable) {
            $out['reason'] = 'unreachable';

            return $out;
        }

        $out['status'] = $response->status();

        if ($response->redirect()) {
            $out['redirect_to'] = parse_url((string) $response->header('Location'), PHP_URL_HOST) ?: (string) $response->header('Location');
            $out['checks']['reachable'] = true;
            $out['reason'] = 'redirects';

            return $out;
        }

        $out['checks']['reachable'] = $response->successful();
        $out['ok'] = $response->successful() && $out['checks']['utm'];
        $out['reason'] = $out['ok'] ? null : ($response->successful() ? 'utm_missing' : 'status');

        return $out;
    }

    /** The addresses a name points to; a seam so a test does not need a network. @return list<string> */
    protected function resolve(string $host): array
    {
        $found = @gethostbynamel($host);

        return $found === false ? [] : array_values($found);
    }

    /** @param  array<string,string|null>  $params */
    private function withParams(string $url, array $params): string
    {
        $params = array_filter($params, fn ($v, $k) => $v !== null && $v !== '' && is_string($k), ARRAY_FILTER_USE_BOTH);

        if ($params === []) {
            return $url;
        }

        $hash = '';

        if (($at = strpos($url, '#')) !== false) {
            $hash = substr($url, $at);
            $url = substr($url, 0, $at);
        }

        // What the address already carries stays; the link's own parameters are added after it.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $present);
        $add = array_diff_key($params, $present);

        return $add === [] ? $url.$hash : $url.(str_contains($url, '?') ? '&' : '?').http_build_query($add).$hash;
    }

    /** @param  array<string,string|null>  $params */
    private function carries(string $final, array $params): bool
    {
        parse_str((string) parse_url($final, PHP_URL_QUERY), $q);

        foreach (self::UTM as $key) {
            if (! empty($params[$key]) && ($q[$key] ?? null) !== $params[$key]) {
                return false;
            }
        }

        return true;
    }
}
