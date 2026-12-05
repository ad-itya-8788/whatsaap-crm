<?php

// Ye file team invite endpoints ke liye hai.

use App\Http\Controllers\Api\InvitationController;
use Illuminate\Support\Facades\Route;

Route::prefix('invitations/{token}')->where(['token' => '[A-Za-z0-9_-]{43}'])
    ->middleware('throttle:10,1,invitations')->group(function () {
        try {
            Route::get('/peek', [InvitationController::class, 'peek']);
            Route::post('/redeem', [InvitationController::class, 'redeem']);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    });

Route::prefix('app/invitations')->middleware(['auth:sanctum', 'active', 'account', 'module:team', 'role:owner'])->group(function () {
    try {
        Route::get('/', [InvitationController::class, 'index']);
        Route::post('/', [InvitationController::class, 'store'])->middleware('module:team.create');
        Route::post('/{invitation}/send-email', [InvitationController::class, 'sendEmail'])
            ->whereNumber('invitation')
            ->middleware(['module:team.create', 'throttle:5,1']);
        Route::delete('/{invitation}', [InvitationController::class, 'destroy'])->middleware('module:team.delete');
    } catch (\Throwable $unexpectedError) {
        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
