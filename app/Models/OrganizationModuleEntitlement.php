<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationModuleEntitlement extends Model
{
    protected $fillable = [
        'organization_id',
        'permission_definition_id',
        'granted_by_user_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(PermissionDefinition::class, 'permission_definition_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }
}
