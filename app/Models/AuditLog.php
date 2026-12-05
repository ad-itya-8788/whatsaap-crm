<?php

// Ye platform audit log ka model hai. Sirf non-sensitive metadata store hota hai.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    protected $fillable = [
        'actor_user_id',
        'organization_id',
        'action',
        'target_type',
        'target_id',
        'reason',
        'metadata',
        'ip_address',
    ];

    protected $casts = [
        'metadata' => 'array',
        'target_id' => 'integer',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
