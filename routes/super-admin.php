<?php

use App\Http\Controllers\SuperAdmin\DashboardController;
use App\Http\Controllers\SuperAdmin\DirectoryController;
use App\Http\Controllers\SuperAdmin\OrganizationController;
use App\Http\Controllers\SuperAdmin\RoleController;
use App\Http\Controllers\SuperAdmin\SettingsController;
use App\Http\Controllers\SuperAdmin\UserController;
use App\Http\Controllers\SuperAdmin\WhatsAppAccountController;
use App\Support\BackendExceptionLog;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'super_admin'])
    ->prefix('super-admin')
    ->name('super-admin.')
    ->group(function () {
        try {
            Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
            Route::get('/dashboard-data', [DashboardController::class, 'data'])->name('dashboard.data');

            Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
            Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
            Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
            Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');
            Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
            Route::put('/organizations/{organization}/entitlements', [OrganizationController::class, 'updateEntitlements'])->name('organizations.entitlements.update');

            Route::prefix('/organizations/{organization}/directory/{directory}')
                ->where(['directory' => 'contacts|tags|knowledge|templates|broadcasts'])
                ->controller(DirectoryController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('directory.index');
                    Route::post('/', 'store')->name('directory.store');
                    Route::put('/{record}', 'update')->whereNumber('record')->name('directory.update');
                    Route::delete('/{record}', 'destroy')->whereNumber('record')->name('directory.destroy');
                });

            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
            Route::post('/users', [UserController::class, 'store'])->name('users.store');
            Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');

            Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])->middleware('throttle:password-reset')->name('users.password-reset');

            Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
            Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
            Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
            Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

            Route::get('/whatsapp/accounts', [WhatsAppAccountController::class, 'accounts'])->name('whatsapp.accounts');
            Route::get('/whatsapp/numbers', [WhatsAppAccountController::class, 'numbers'])->name('whatsapp.numbers');

            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
            Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    });
