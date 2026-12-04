<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class AccountContext
{
    public const REQUEST_KEY = 'crm.account_owner_id';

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
            if (! $user->is_active) {
                return null;
            }

            if ($user->isOwner()) {
                return (int) $user->id;
            }

            $owner = $user->owner_id ? User::query()->find($user->owner_id) : null;
            $role = $user->assignedRole;

            return $owner?->is_active && $owner->isOwner() && $role
                && ((int) $role->owner_id === (int) $owner->id
                    || ($role->owner_id === null && in_array($role->slug, ['agent', 'viewer'], true)))
                ? (int) $owner->id : null;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public static function resolve(User $user): User
    {
        try {
            abort_unless($user->is_active, 403, 'Your account has been deactivated.');

            if ($user->isOwner()) {
                self::setOwnerId((int) $user->id);

                return $user;
            }

            $ownerId = self::ownerIdFor($user);
            abort_unless($ownerId, 403, 'This account is inactive or unavailable.');
            $owner = User::query()->findOrFail($ownerId);

            self::setOwnerId((int) $owner->id);

            return $owner;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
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
