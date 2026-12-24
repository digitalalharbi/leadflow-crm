<?php

namespace App\Models;

use App\Domain\Qualification\QualificationEngine;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One workspace's qualification rules: which criteria count and how. Off until the workspace turns it on.
 *
 * The criteria themselves are a fixed vocabulary in code ({@see QualificationEngine});
 * this row only chooses which are on, whether each is required, and the numbers a criterion takes.
 */
class QualificationProfile extends Model
{
    use BelongsToTenant;

    protected $fillable = ['is_enabled', 'criteria', 'min_matches', 'updated_by', 'project_id', 'version'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'criteria' => 'array', 'min_matches' => 'integer', 'version' => 'integer'];
    }
}
