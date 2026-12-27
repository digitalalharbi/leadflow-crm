<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Request;

/**
 * Records security-relevant actions. Deliberately narrow: logins, user and
 * permission changes, integration changes, tenant settings, deletions.
 * Routine CRUD lives in lead_activities instead.
 */
class AuditLogger
{
    public function log(string $action, ?User $actor = null, ?Model $subject = null, array $changes = []): void
    {
        AuditLog::create([
            'tenant_id' => $actor?->tenant_id,
            'user_id' => $actor?->id,
            'action' => $action,
            'auditable_type' => $subject ? $subject::class : null,
            'auditable_id' => $subject?->getKey(),
            'changes' => $this->redact($changes) ?: null,
            'ip' => Request::ip(),
            'user_agent' => substr((string) Request::userAgent(), 0, 512),
        ]);
    }

    /** A person's address as the trail may keep it: enough to tell which one, not enough to write to them (a***@example.com). */
    public static function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 1).'***@'.$domain;
    }

    /** An address without what can carry a secret: no credentials, no query, no fragment (https://host/path). */
    public static function safeUrl(?string $url): ?string
    {
        $parts = $url ? parse_url($url) : false;

        return $parts && isset($parts['host']) ? ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '') : null;
    }

    /** Secrets must never land in the audit trail. */
    /**
     * A row in one company's own trail written by something outside it — the platform, a support session — so the
     * company sees that it happened. `$actor` is the company's person it happened as, if any.
     */
    public function logForTenant(int $tenantId, string $action, ?User $actor = null, ?Model $subject = null, array $changes = []): void
    {
        AuditLog::create([
            'tenant_id' => $tenantId,
            'user_id' => $actor?->id,
            'action' => $action,
            'auditable_type' => $subject ? $subject::class : null,
            'auditable_id' => $subject?->getKey(),
            'changes' => $this->redact($changes) ?: null,
            'ip' => Request::ip(),
            'user_agent' => substr((string) Request::userAgent(), 0, 512),
        ]);
    }

    private function redact(array $changes): array
    {
        $sensitive = ['password', 'secret', 'token', 'credentials', 'access_token', 'client_secret', 'api_key'];

        foreach ($changes as $key => $value) {
            foreach ($sensitive as $needle) {
                if (str_contains(strtolower((string) $key), $needle)) {
                    $changes[$key] = '[redacted]';

                    continue 2;
                }
            }

            if (is_array($value)) {
                $changes[$key] = $this->redact($value);
            }
        }

        return $changes;
    }
}
