<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class AutomationVersion extends Model
{
    use BelongsToAccount;

    public const UPDATED_AT = null;
    protected $guarded = ['id', 'owner_id'];
    protected $casts = ['graph' => 'array'];

    public function flow()
    {
        return $this->belongsTo(AutomationFlow::class, 'flow_id')->withTrashed();
    }
}
