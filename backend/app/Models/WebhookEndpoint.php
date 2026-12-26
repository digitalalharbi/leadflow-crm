<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class WebhookEndpoint extends Model
{
    use BelongsToTenant, HasFactory, HasUuid;

    protected $fillable = [
        'integration_id', 'key', 'secret_hash', 'signing_key', 'label',
        'is_active', 'last_received_at', 'received_count',
    ];

    protected $hidden = ['secret_hash', 'signing_key'];

    /** Set only on the instance that has just issued or rotated the key: the one time it can be shown. */
    public ?string $plainSigningKey = null;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'last_received_at' => 'datetime', 'signing_key' => 'encrypted'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** Returns [endpoint, plaintextSecret]. The secret is shown exactly once. */
    public static function issue(?int $integrationId = null, ?string $label = null): array
    {
        $secret = Str::random(48);

        $endpoint = static::create([
            'integration_id' => $integrationId,
            'key' => Str::lower(Str::random(32)),
            'secret_hash' => Hash::make($secret),
            'label' => $label,
            'signing_key' => $signing = Str::random(48),
        ]);
        $endpoint->plainSigningKey = $signing;

        return [$endpoint, $secret];
    }

    /** A new signing key, returned once; the old one stops working at once. */
    public function rotateSigningKey(): string
    {
        $key = Str::random(48);
        $this->update(['signing_key' => $key]);

        return $key;
    }

    /** The seconds a signed delivery's timestamp may differ from ours, either way. */
    public const SIGNATURE_WINDOW = 300;

    /**
     * Whether a delivery's optional signature headers hold: HMAC-SHA256 of "{timestamp}.{raw body}" under the signing key, compared in
     * constant time, with the timestamp inside the window. Null when neither header is present (the shared secret alone, as before),
     * true when both are present and right, false when either is present and wrong, expired, or there is no key to check against.
     */
    public function signatureHolds(?string $timestamp, ?string $signature, string $rawBody, ?int $now = null): ?bool
    {
        if (blank($timestamp) && blank($signature)) {
            return null;
        }

        if (blank($timestamp) || blank($signature) || blank($this->signing_key) || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > self::SIGNATURE_WINDOW) {
            return false;
        }

        $given = strtolower(preg_replace('/^sha256=/i', '', trim($signature)));

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->signing_key), $given);
    }

    public function verifySecret(string $secret): bool
    {
        return Hash::check($secret, $this->secret_hash);
    }
}
