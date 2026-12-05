<?php

// Ye file signed-in user ki profile aur permissions format karna ke liye hai.

namespace App\Support;

use App\Models\User;

class SessionUser
{
    public static function payload(User $user): array
    {
        try {
            $verified = ! $user->requiresSignupVerification();

            return [
                'id' => $user->id,
                'name' => $user->name,
                'full_name' => $user->name,
                'email' => $user->email,
                'account_owner_id' => $user->accountOwnerId(),
                'is_owner' => $user->isOwner(),
                'is_super_admin' => $user->isSuperAdmin(),
                'role' => $user->isOwner() ? 'owner' : $user->assignedRole?->slug,
                'role_id' => $user->role_id,
                'role_name' => $user->assignedRole?->name ?? ($user->isOwner() ? 'Owner' : null),
                'module_access' => $verified ? $user->allowedModules() : [],
                'permissions' => $verified ? $user->permissionActions() : [],
                'modules' => \App\Models\Role::MODULES,
                'avatar_url' => $user->avatar_url,
                'email_verified_at' => $user->email_verified_at,
            ];
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
