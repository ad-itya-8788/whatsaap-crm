<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('inbox-activity.{userId}', function ($user, $userId) {
    try {
        return $user->is_active && $user->hasModuleAccess('inbox') && (string) $user->id === (string) $userId;
    } catch (\Throwable $unexpectedError) {
        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
