<?php

use App\Http\Controllers\SuperAdmin\DashboardController;
use App\Http\Controllers\SuperAdmin\OperationsController;
use App\Http\Controllers\SuperAdmin\ReportsController;
use App\Http\Controllers\SuperAdmin\SystemHealthController;
use App\Http\Controllers\SuperAdmin\DirectoryController;
use App\Http\Controllers\SuperAdmin\OrganizationController;
use App\Http\Controllers\SuperAdmin\RoleController;
use App\Http\Controllers\SuperAdmin\SettingsController;
use App\Http\Controllers\SuperAdmin\UserController;
use App\Http\Controllers\SuperAdmin\WhatsAppAccountController;
use App\Http\Controllers\SuperAdmin\WorkspaceRoleController;
use App\Support\BackendExceptionLog;
use App\Models\Organization;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'super_admin'])
    ->prefix('super-admin')
    ->name('super-admin.')
    ->group(function () {
        try {
            Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
            Route::get('/dashboard-data', [DashboardController::class, 'data'])->name('dashboard.data');
            Route::inertia('/automations', 'SuperAdmin/Automations');
            Route::get('/automations/data', [\App\Http\Controllers\Api\AutomationController::class, 'platform']);
            Route::inertia('/message-queue', 'SuperAdmin/MessageQueue');
            Route::get('/message-queue/data', [\App\Http\Controllers\Api\MessageQueueController::class, 'adminIndex']);
            Route::post('/message-queue/data', [\App\Http\Controllers\Api\MessageQueueController::class, 'adminUpdate'])
                ->middleware('throttle:send');
            Route::get('/system-health', [SystemHealthController::class, 'index'])->name('system-health');
            Route::get('/reports', [ReportsController::class, 'index'])->name('reports');
            Route::prefix('/reports/{organization}')->whereNumber('organization')
                ->controller(\App\Http\Controllers\Api\TemplateSendReportController::class)->group(function (): void {
                    Route::get('/template-sends', 'organization')->name('reports.template-sends');
                    Route::get('/inbox', 'conversations')->name('reports.inbox');
                    Route::get('/inbox/{conversation}', 'history')->whereNumber('conversation')->name('reports.inbox.history');
                    Route::get('/inbox/{conversation}/media/{message}', 'media')
                        ->whereNumber(['conversation', 'message'])->name('reports.inbox.media');
                });
            Route::get('/reports/organizations', [ReportsController::class, 'organizations'])->name('reports.organizations');
            Route::get('/reports/{organization}/data', [ReportsController::class, 'data'])->whereNumber('organization')->name('reports.data');
            Route::post('/reports/{organization}/exports', [ReportsController::class, 'createExport'])
                ->whereNumber('organization')->middleware('throttle:6,1,organization-reports')->name('reports.export.create');
            Route::get('/reports/exports/{export}', [ReportsController::class, 'exportStatus'])->whereUuid('export')->name('reports.export.status');
            Route::get('/reports/exports/{export}/download', [ReportsController::class, 'downloadExport'])->whereUuid('export')->name('reports.export.download');
            Route::get('/operations/{resource}', [OperationsController::class, 'index'])
                ->whereIn('resource', ['conversations', 'failed-messages', 'ai-configurations', 'api-keys', 'api-requests', 'webhooks'])
                ->name('operations.index');
            Route::patch('/organizations/{organization}/operations/{resource}/{record}/disable', [OperationsController::class, 'disable'])
                ->whereIn('resource', ['ai-configurations', 'api-keys', 'webhooks'])->whereNumber('record')
                ->name('operations.disable');

            Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
            Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
            Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
            Route::get('/organizations/{organization}', fn (Organization $organization) =>
                redirect()->route('super-admin.organizations.show', $organization));
            Route::get('/organizations/{organization}/overview', [OrganizationController::class, 'show'])->name('organizations.show');
            Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
            Route::put('/organizations/{organization}/entitlements', [OrganizationController::class, 'updateEntitlements'])->name('organizations.entitlements.update');

            Route::prefix('/organizations/{organization}')->name('organization.')->group(function () {
                Route::get('/users', [UserController::class, 'index'])->name('users.index');
                Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
                Route::post('/users', [UserController::class, 'store'])->name('users.store');
                Route::get('/users/{user}', [UserController::class, 'showWorkspaceMember'])->whereNumber('user')->name('users.show');
                Route::get('/access/{tab}', [OrganizationController::class, 'access'])
                    ->whereIn('tab', ['roles', 'permissions', 'module-access', 'invitations'])->name('access');
                Route::post('/roles', [WorkspaceRoleController::class, 'save'])->name('roles.store');
                Route::put('/roles/{record}', [WorkspaceRoleController::class, 'save'])->whereNumber('record')->name('roles.update');
                Route::delete('/roles/{record}', [WorkspaceRoleController::class, 'destroy'])->whereNumber('record')->name('roles.destroy');
                Route::get('/whatsapp', [WhatsAppAccountController::class, 'workspace'])->name('whatsapp');
                Route::post('/whatsapp', [WhatsAppAccountController::class, 'saveWorkspace'])
                    ->middleware('throttle:6,1,sa-whatsapp-save')->name('whatsapp.save');
                Route::delete('/whatsapp', [WhatsAppAccountController::class, 'disconnectWorkspace'])
                    ->middleware('throttle:6,1,sa-whatsapp-disconnect')->name('whatsapp.disconnect');
                Route::post('/whatsapp/refresh', [WhatsAppAccountController::class, 'refreshWorkspace'])
                    ->middleware('throttle:4,1,sa-wa-refresh')->name('whatsapp.refresh');
                Route::get('/reports', [ReportsController::class, 'index'])->name('reports');
                Route::post('/templates/sync', [DirectoryController::class, 'syncTemplates'])
                    ->middleware('throttle:3,1')->name('templates.sync');
                Route::get('/broadcasts/{record}/recipients', [DirectoryController::class, 'recipients'])
                    ->whereNumber('record')->name('broadcasts.recipients');
                Route::get('/settings', [OrganizationController::class, 'workspaceSettings'])->name('settings');
                Route::get('/operations/{resource}', [OperationsController::class, 'workspaceIndex'])
                    ->whereIn('resource', ['conversations', 'messages', 'failed-messages', 'ai-configurations', 'api-keys', 'api-requests', 'webhooks', 'webhook-events', 'enquiry-mappings'])
                    ->name('operations');
            });

            Route::prefix('/organizations/{organization}/directory/{directory}')
                ->whereIn('directory', ['contacts', 'tags', 'knowledge', 'templates', 'broadcasts', 'quick-replies'])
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
            Route::post('/users/{user}/revoke-sessions', [UserController::class, 'revokeSessions'])->name('users.revoke-sessions');

            Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
            Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
            Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
            Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

            Route::get('/whatsapp/accounts', [WhatsAppAccountController::class, 'accounts'])->name('whatsapp.accounts');
            Route::redirect('/whatsapp/numbers', '/super-admin/whatsapp/accounts')->name('whatsapp.numbers');
            Route::post('/organizations/{organization}/whatsapp/{record}/verify', [WhatsAppAccountController::class, 'verify'])
                ->whereNumber('record')->middleware('throttle:6,1,sa-whatsapp-verify')->name('whatsapp.verify');

            Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
            Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        } catch (Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    });
