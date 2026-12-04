<?php

// Ye file realtime private channels aur access rules ke liye hai.

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('inbox-activity.{ownerId}.{userId}', function ($user, $ownerId, $userId) {
    try {
        return \App\Support\AccountContext::ownerIdFor($user) === (int) $ownerId && $user->hasModuleAccess('inbox') && (string) $user->id === (string) $userId;
    } catch (\Throwable $unexpectedError) {
        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
