<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What happened in a run, one row per moment; the key makes the same moment impossible to write twice. */
class ContactSequenceStep extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['contact_sequence_run_id', 'attempt', 'kind', 'result', 'detail', 'idempotency_key'];
}
