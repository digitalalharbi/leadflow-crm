<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A hostname a workspace claims for its landing pages, and the proof of it. Ownership only: nothing serves from it. */
class LandingDomain extends Model
{
    use BelongsToTenant, HasUuid;

    public const STATUSES = ['pending', 'verified', 'lapsed'];

    protected $fillable = ['landing_form_id', 'hostname', 'verification_token', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'last_checked_at' => 'datetime'];
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(LandingForm::class, 'landing_form_id');
    }

    public function recordName(): string
    {
        return '_mohtam-verify.'.$this->hostname;
    }

    public function recordValue(): string
    {
        return 'mohtam-verify='.$this->verification_token;
    }
}
