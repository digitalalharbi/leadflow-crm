<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A web address a workspace has said its links may send people to. Everything else is refused. */
class TrackingApprovedHost extends Model
{
    use BelongsToTenant;

    protected $fillable = ['host', 'created_by'];
}
