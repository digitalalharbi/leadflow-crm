<?php

namespace App\Domain\Tracking\External;

use App\Models\FormPublicKey;
use App\Models\LandingForm;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Str;

/**
 * The keys of a form that lives on the customer's own website.
 *
 *   public key   `mtpk_` + 32 random characters. Lookup is by SHA-256; the key is shown once, when made, and only its first
 *                characters after that. It is public by nature (it sits in a page), so what it can do is narrow: it submits
 *                to ONE form, from the origins listed.
 *   secret       `mtsk_` + 40 random characters, for the signed webhook of a customer's own server. Kept encrypted (a signature
 *                can only be checked with it), shown once, never serialised.
 *
 * Nothing here trusts what the caller says about whose form it is: the key names the form, the form names the workspace.
 */
class ExternalFormKeys
{
    public const MAX_ORIGINS = 10;

    public const TOLERANCE_SECONDS = 300;

    public function __construct(private TenantContext $context) {}

    /** @return array{key:FormPublicKey, public_key:string, signing_secret:string} */
    public function issue(LandingForm $form, string $name, array $origins, ?User $by): array
    {
        $public = 'mtpk_'.Str::random(32);
        $secret = 'mtsk_'.Str::random(40);

        $key = FormPublicKey::create([
            'project_id' => $form->project_id,
            'landing_form_id' => $form->id,
            'name' => $name,
            'key_prefix' => substr($public, 0, 9),
            'key_hash' => hash('sha256', $public),
            'signing_secret' => $secret,
            'allowed_origins' => $origins,
            'status' => 'active',
            'created_by' => $by?->id,
        ]);

        return ['key' => $key, 'public_key' => $public, 'signing_secret' => $secret];
    }

    /**
     * Which key a public caller holds — or nothing. A revoked key, an unpublished form and a suspended workspace are the same
     * answer as a key that never existed, so a key cannot be probed.
     *
     * @return array{key:FormPublicKey, form:LandingForm}|null
     */
    public function resolve(string $presented): ?array
    {
        if (! preg_match('/^mtpk_[A-Za-z0-9]{32}$/', $presented)) {
            return null;
        }

        return $this->context->withoutScope(function () use ($presented) {
            $key = FormPublicKey::withoutGlobalScopes()->where('key_hash', hash('sha256', $presented))->first();

            if ($key === null || ! $key->isActive()) {
                return null;
            }

            $form = LandingForm::withoutGlobalScopes()->find($key->landing_form_id);

            // The form must be the very workspace's the key was made in, and live.
            if ($form === null || $form->tenant_id !== $key->tenant_id || ! $form->isPublished() || $form->default_link_id === null) {
                return null;
            }

            return ['key' => $key, 'form' => $form];
        });
    }

    /**
     * Origins are written as scheme + host (+ port): `https://example.com`, or `https://*.example.com` for every sub-domain
     * of it. No path, no query, no bare `*`. Plain http only for the machine's own address.
     *
     * @param  list<string>  $given
     * @return array{origins:list<string>, errors:list<string>}
     */
    public static function normalizeOrigins(array $given): array
    {
        $out = [];
        $errors = [];

        foreach (array_slice($given, 0, 50) as $raw) {
            $raw = strtolower(trim((string) $raw));

            if ($raw === '') {
                continue;
            }

            if (! preg_match('#^(https?)://((?:\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*)(:\d{1,5})?$#', $raw, $m)) {
                $errors[] = $raw;

                continue;
            }

            $host = $m[2];
            $local = in_array($host, ['localhost', '127.0.0.1'], true);

            if ($m[1] === 'http' && ! $local) {
                $errors[] = $raw;

                continue;
            }

            // A wildcard needs a registrable-looking tail: `https://*.com` would be everybody.
            if (str_starts_with($host, '*.') && substr_count($host, '.') < 2) {
                $errors[] = $raw;

                continue;
            }

            $out[$raw] = true;
        }

        $origins = array_keys($out);

        if (count($origins) > self::MAX_ORIGINS) {
            $errors[] = 'too_many';
        }

        return ['origins' => array_slice($origins, 0, self::MAX_ORIGINS), 'errors' => $errors];
    }

    /** Is the browser's own `Origin` one the key lists? No list means no browser — only the signed webhook. */
    public static function originAllowed(FormPublicKey $key, ?string $origin): bool
    {
        $list = (array) $key->allowed_origins;
        $origin = strtolower(trim((string) $origin));

        if ($origin === '' || $list === []) {
            return false;
        }

        foreach ($list as $allowed) {
            if ($allowed === $origin) {
                return true;
            }

            if (str_contains($allowed, '://*.')) {
                [$scheme, $tail] = explode('://*.', $allowed, 2);
                $tail = preg_replace('/:\d+$/', '', $tail);
                $port = preg_match('/:(\d+)$/', $allowed, $pm) ? ':'.$pm[1] : '';

                if (preg_match('#^'.preg_quote($scheme, '#').'://[a-z0-9-]+(?:\.[a-z0-9-]+)*\.'.preg_quote($tail, '#').preg_quote($port, '#').'$#', $origin)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `X-Mohtam-Signature: t=<unix seconds>,v1=<hex hmac-sha256 of "<t>.<raw body>">`. A stale or future timestamp is refused, so a
     * captured request cannot be replayed later; the submission id makes an immediate replay the same submission.
     */
    public function signatureValid(FormPublicKey $key, ?string $header, string $rawBody, ?int $now = null): bool
    {
        if ($header === null || ! preg_match('/^t=(\d{9,12}),v1=([a-f0-9]{64})$/', trim($header), $m)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $m[1]) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$rawBody, (string) $key->signing_secret), $m[2]);
    }
}
