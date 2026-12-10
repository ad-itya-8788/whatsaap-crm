<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutomationFlow extends Model
{
    use BelongsToAccount, SoftDeletes;

    protected $attributes = ['revision' => 1, 'active' => false, 'priority' => 100];
    protected $guarded = ['id', 'owner_id'];
    protected $casts = ['draft' => 'array', 'active' => 'boolean'];

    public function published()
    {
        return $this->belongsTo(AutomationVersion::class, 'published_version_id');
    }
}
