<?php

// Ye Super Admin module ke dedicated web routes hain. Har route auth + active + super_admin
// middleware se protected hai, isliye direct URL access bhi sirf platform admin ko milta hai.

use App\Http\Controllers\SuperAdmin\AuditLogController;
use App\Http\Controllers\SuperAdmin\DashboardController;
use App\Http\Controllers\SuperAdmin\OrganizationController;
use App\Http\Controllers\SuperAdmin\QuotaController;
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
            Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');

            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');

            Route::get('/whatsapp/accounts', [WhatsAppAccountController::class, 'accounts'])->name('whatsapp.accounts');
            Route::get('/whatsapp/numbers', [WhatsAppAccountController::class, 'numbers'])->name('whatsapp.numbers');

            Route::get('/quotas', [QuotaController::class, 'index'])->name('quotas.index');

            Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    });
