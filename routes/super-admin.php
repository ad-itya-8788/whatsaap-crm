<?php

use App\Http\Controllers\SuperAdmin\AuditLogController;
use App\Http\Controllers\SuperAdmin\DashboardController;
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

            Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
            Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
            Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
            Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');
            Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
            Route::put('/organizations/{organization}/entitlements', [OrganizationController::class, 'updateEntitlements'])->name('organizations.entitlements.update');

            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
            Route::post('/users', [UserController::class, 'store'])->name('users.store');
            Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
            Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');

            Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
            Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
            Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
            Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

            Route::get('/whatsapp/accounts', [WhatsAppAccountController::class, 'accounts'])->name('whatsapp.accounts');
            Route::get('/whatsapp/numbers', [WhatsAppAccountController::class, 'numbers'])->name('whatsapp.numbers');
            Route::put('/whatsapp/accounts/{whatsappConfig}/assign', [WhatsAppAccountController::class, 'assignOrganization'])->name('whatsapp.assign');

            Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    });
