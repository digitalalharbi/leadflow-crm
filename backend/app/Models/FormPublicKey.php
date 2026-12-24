<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The public key of a form that sits on the customer's own website: scoped to one form (and its project), held as a hash,
 * with the origins it may be used from and a signing secret that is kept encrypted and never serialised.
 */
class FormPublicKey extends Model
{
    use BelongsToTenant, HasUuid;

    protected $fillable = ['project_id', 'landing_form_id', 'name', 'key_prefix', 'key_hash', 'signing_secret', 'allowed_origins', 'status', 'created_by'];

    protected $hidden = ['key_hash', 'signing_secret'];

    protected function casts(): array
    {
        return ['allowed_origins' => 'array', 'signing_secret' => 'encrypted', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(LandingForm::class, 'landing_form_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->revoked_at === null;
    }
}
