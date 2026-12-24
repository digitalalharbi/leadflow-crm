<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cost or a revenue figure a person confirmed. The owner report reads these and nothing it guessed. */
class DealEntry extends Model
{
    use BelongsToTenant, HasUuid;

    public const KINDS = ['cost', 'revenue'];

    protected $fillable = ['project_id', 'lead_id', 'kind', 'amount_minor', 'occurred_on', 'label', 'note', 'confirmed_by', 'confirmed_at'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'occurred_on' => 'date', 'confirmed_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
