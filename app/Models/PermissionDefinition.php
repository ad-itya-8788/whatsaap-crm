<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PermissionDefinition extends Model
{
    protected $fillable = [
        'module_key',
        'action_key',
        'label',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function entitlements(): HasMany
    {
        return $this->hasMany(OrganizationModuleEntitlement::class);
    }
}
