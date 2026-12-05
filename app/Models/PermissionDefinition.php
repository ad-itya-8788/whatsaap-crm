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
        'description',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function entitlements(): HasMany
    {
        return $this->hasMany(OrganizationModuleEntitlement::class);
    }
}
