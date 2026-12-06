<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A data-deletion request Meta sent us, kept so its status page has something true to say.
 *
 * Deliberately not tenant-scoped: Meta identifies a person, not a workspace, and the
 * request can touch several. It holds a hash of Meta's user id and a count — nothing
 * that identifies anybody.
 */
class MetaDeletionRequest extends Model
{
    protected $fillable = ['code', 'subject_hash', 'connections_cleared', 'completed_at'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }
}
