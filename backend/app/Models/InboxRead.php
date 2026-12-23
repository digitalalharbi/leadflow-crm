<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboxRead extends Model
{
    use BelongsToTenant;

    protected $table = 'inbox_reads';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'snoozed_at' => 'datetime',
            'marked_unread' => 'boolean',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
