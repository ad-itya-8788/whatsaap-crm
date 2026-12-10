<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;

class AutomationSession extends Model
{
    use BelongsToAccount;

    protected $attributes = ['step' => 0];
    protected $guarded = ['id', 'owner_id'];
    protected $hidden = ['variables', 'state'];
    protected $casts = ['state' => 'array', 'variables' => 'encrypted:array', 'expires_at' => 'datetime'];

    public function version()
    {
        return $this->belongsTo(AutomationVersion::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function events()
    {
        return $this->hasMany(AutomationEvent::class, 'session_id');
    }
}
