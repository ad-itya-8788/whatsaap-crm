<?php

// Ye file request ya job ka workspace owner resolve karna ke liye hai.

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class AccountContext
{
    public const REQUEST_KEY = 'crm.account_owner_id';

    private const RESOLVED_OWNER_KEY = 'crm.resolved_owner';

    /** @var list<int> */
    private static array $runtimeOwnerIds = [];

    public static function setOwnerId(?int $ownerId, ?Request $request = null): void
    {
        try {
            $request ??= request();
            if ($request) {
                $request->attributes->set(self::REQUEST_KEY, $ownerId);
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function currentOwnerId(): ?int
    {
        try {
            if (self::$runtimeOwnerIds !== []) {
                return self::$runtimeOwnerIds[array_key_last(self::$runtimeOwnerIds)];
            }

            if (! app()->bound('request')) {
                return null;
            }

            $request = request();
            if ($request->attributes->has(self::REQUEST_KEY)) {
                $ownerId = $request->attributes->get(self::REQUEST_KEY);

                return $ownerId === null ? null : (int) $ownerId;
            }

            $user = $request->user();
            if (! $user) {
                return null;
            }

            $ownerId = self::ownerIdFor($user);
            $request->attributes->set(self::REQUEST_KEY, $ownerId);

            return $ownerId;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function ownerIdFor(User $user): ?int
    {
        try {
            $owner = self::verifiedOwner($user);

            return $owner && ! $owner->requiresSignupVerification() ? (int) $owner->id : null;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function resolve(User $user): User
    {
        try {
            abort_unless($user->is_active, 403, 'Your account has been deactivated.');

            $owner = self::verifiedOwner($user);
            abort_unless($owner, 403, 'This account is inactive or unavailable.');

            self::setOwnerId((int) $owner->id);

            return $owner;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private static function verifiedOwner(User $user): ?User
    {
        $attributes = app()->bound('request') ? request()->attributes : null;
        $cached = $attributes?->get(self::RESOLVED_OWNER_KEY);
        if ($cached && $cached['user'] === $user) {
            return $cached['owner'];
        }

        $owner = null;
        if ($user->is_active) {
            if ($user->isSuperAdmin()) {
                // Platform administrators sign in through the normal users table. Their
                // workspace scope resolves to themselves; tenant rows are only readable
                // through the bounded Super Admin panel queries.
                $owner = $user;
            } elseif ($user->isOwner()) {
                $owner = $user;
            } elseif ($user->owner_id && ($role = $user->assignedRole)
                && $role->is_active !== false && ! in_array($role->slug, ['owner', 'super_admin'], true)
                && ($role->owner_id === null || (int) $role->owner_id === (int) $user->owner_id)) {
                $candidate = $user->owner;
                if ($candidate?->is_active && $candidate->isOwner()) {
                    $owner = $candidate;
                }
            }
        }
        $attributes?->set(self::RESOLVED_OWNER_KEY, ['user' => $user, 'owner' => $owner]);

        return $owner;
    }

    public static function runFor(int $ownerId, callable $callback): mixed
    {
        try {
            self::$runtimeOwnerIds[] = $ownerId;

            try {
                return $callback();
            } finally {
                array_pop(self::$runtimeOwnerIds);
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
