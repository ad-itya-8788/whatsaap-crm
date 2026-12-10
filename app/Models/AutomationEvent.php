<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class AutomationEvent extends Model
{
    use BelongsToAccount;

    public const UPDATED_AT = null;
    protected $guarded = ['id', 'owner_id'];
}
