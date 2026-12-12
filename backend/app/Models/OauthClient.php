<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An assistant program that registered to ask for approval. Public: it belongs to no company and holds no secret. */
class OauthClient extends Model
{
    protected $fillable = ['client_id', 'name', 'redirect_uris'];

    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }
}
