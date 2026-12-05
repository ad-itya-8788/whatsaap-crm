<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationRolePermission extends Model
{
    protected $fillable = [
        'organization_id',
        'role_id',
        'permission_definition_id',
        'assigned_by_user_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(PermissionDefinition::class, 'permission_definition_id');
    }
}
