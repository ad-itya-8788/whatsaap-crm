<?php

// Ye file CRM API endpoints, permissions aur webhook routes ke liye hai.

use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AdminEnquiryController;
use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\ApiKeyIntegrationController;
use App\Http\Controllers\Api\ApiIntegrationTestController;
use App\Http\Controllers\Api\ApiMessageReportController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BroadcastController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\ConversationNoteController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\MemberPresenceController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\QuickReplyController;
use App\Http\Controllers\Api\RealtimeSyncController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TemplateController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WhatsappController;
use App\Http\Controllers\Api\WhatsappWebhookController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Support\BackendExceptionLog;
use Illuminate\Support\Facades\Route;

require __DIR__.'/public_api.php';
require __DIR__.'/invitations.php';

Route::get('/whatsapp/webhook', [WhatsappWebhookController::class, 'verify'])->name('whatsapp.webhook.verify');
Route::post('/whatsapp/webhook', [WhatsappWebhookController::class, 'handle'])->middleware('throttle:webhook');

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/mobile/login', [AuthController::class, 'mobileLogin'])->middleware('throttle:login');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

Route::middleware(['auth:sanctum', 'active', 'account'])->group(function () {
    try {
        Route::get('/user', [AuthController::class, 'user']);
        Route::post('/mobile/broadcasting/auth', [\Illuminate\Broadcasting\BroadcastController::class, 'authenticate']);

        Route::prefix('app')->group(function () {
            try {
                Route::prefix('automations')->middleware('module:automations')
                    ->controller(\App\Http\Controllers\Api\AutomationController::class)->group(function () {
                        Route::get('/', 'overview');
                        Route::get('/options', 'options');
                        Route::get('/conversations', 'contacts')->middleware('module:automations.manage');
                        Route::post('/test', 'testFlow')->middleware(['module:automations.edit,automations.create', 'throttle:automation']);
                        Route::post('/flows', 'store')->middleware(['module:automations.create', 'throttle:automation']);
                        Route::get('/flows/{automation}', 'show')->whereNumber('automation');
                        Route::get('/flows/{automation}/executions', 'executions')->whereNumber('automation')->middleware(['module:automations.sessions', 'module:automations.logs']);
                        Route::get('/flows/{automation}/executions/{session}', 'execution')->whereNumber(['automation', 'session'])->middleware(['module:automations.sessions', 'module:automations.logs']);
                        Route::patch('/flows/{automation}', 'update')->whereNumber('automation')->middleware(['module:automations.edit', 'throttle:automation']);
                        Route::delete('/flows/{automation}', 'destroy')->whereNumber('automation')->middleware(['module:automations.delete', 'throttle:automation']);
                        Route::post('/flows/{automation}/duplicate', 'duplicate')->whereNumber('automation')->middleware(['module:automations.create', 'throttle:automation']);
                        Route::post('/flows/{automation}/publish', 'publish')->whereNumber('automation')->middleware(['module:automations.publish', 'throttle:automation']);
                        Route::post('/flows/{automation}/activation', 'activation')->whereNumber('automation')->middleware(['module:automations.activate', 'throttle:automation']);
                        Route::post('/flows/{automation}/start', 'start')->whereNumber('automation')->middleware(['module:automations.manage', 'throttle:automation']);
                        Route::post('/sessions/{session}', 'session')->whereNumber('session')->middleware(['module:automations.manage', 'throttle:automation']);
                    });
                Route::get('/message-queue', [\App\Http\Controllers\Api\MessageQueueController::class, 'index'])->middleware('module:message_queue');
                Route::post('/message-queue', [\App\Http\Controllers\Api\MessageQueueController::class, 'update'])
                    ->middleware(['module:message_queue', 'module:message_queue.manage', 'throttle:send']);
                Route::get('/realtime/sync', [RealtimeSyncController::class, 'index'])->middleware('module:inbox');
                Route::get('/presence', [MemberPresenceController::class, 'index'])->middleware('module:inbox,team');
                Route::put('/presence', [MemberPresenceController::class, 'update'])->middleware('throttle:15,1')->middleware('module:inbox.edit,team.edit');
                Route::get('/contacts/export', [ContactController::class, 'export'])->middleware('module:contacts.export');
                Route::get('/contacts/import-template', [ContactController::class, 'importTemplate'])->middleware('module:contacts.create');
                Route::post('/contacts/import', [ContactController::class, 'import'])->middleware(['module:contacts.create', 'throttle:contact-import']);
                Route::get('/contacts/import/{importId}', [ContactController::class, 'importStatus'])->middleware('module:contacts.create');
                Route::get('/member-avatars/{member}', [SettingsController::class, 'avatar'])->whereNumber('member');
                Route::post('/profile', [SettingsController::class, 'updateProfile'])->middleware('module:settings.edit');
                Route::post('/password', [SettingsController::class, 'updatePassword'])->middleware('module:settings.edit');
                Route::get('/sessions', [SettingsController::class, 'sessions'])->middleware('module:settings');
                Route::delete('/sessions', [SettingsController::class, 'destroySessions'])->middleware('module:settings.delete');
                Route::get('/inbox-settings', [SettingsController::class, 'inboxSettings'])->middleware('module:settings,inbox');
                Route::patch('/inbox-settings', [SettingsController::class, 'updateInboxSettings'])->middleware('module:settings.edit');

                Route::apiResource('contacts', ContactController::class)->middleware('module:contacts')->only(['index', 'show']);
                Route::apiResource('contacts', ContactController::class)->only(['store', 'update', 'destroy'])
                    ->middlewareFor('store', 'module:contacts.create')
                    ->middlewareFor('update', 'module:contacts.edit')
                    ->middlewareFor('destroy', 'module:contacts.delete');
                Route::get('/contacts/{contact}/notes', [ContactController::class, 'notes'])->middleware('module:contacts');
                Route::post('/contacts/{contact}/notes', [ContactController::class, 'storeNote'])->middleware('module:contacts.create');
                Route::delete('/contacts/{contact}/notes/{note}', [ContactController::class, 'destroyNote'])->middleware('module:contacts.delete');
                Route::put('/contacts/{contact}/tags', [ContactController::class, 'syncTags'])->middleware('module:contacts.edit');

                Route::put('/conversations/{conversation}/tags', [ContactController::class, 'syncConversationTags'])->middleware(['module:inbox.edit', 'conversation.access']);
                Route::get('/whatsapp/status', [WhatsappController::class, 'status'])->middleware('module:dashboard,settings');
                Route::get('/whatsapp/account-information', [WhatsappController::class, 'accountInformation'])->middleware('module:dashboard');
                Route::get('/workspace/summary', [WorkspaceController::class, 'summary'])->middleware('module:workspace');
                Route::get('/tags', [TagController::class, 'index'])->middleware('module:workspace,inbox,contacts');
                Route::apiResource('tags', TagController::class)->only(['store', 'update', 'destroy'])
                    ->middlewareFor('store', 'module:workspace.create')
                    ->middlewareFor('update', 'module:workspace.edit')
                    ->middlewareFor('destroy', 'module:workspace.delete');

                Route::get('/conversations', [ConversationController::class, 'index'])->middleware('module:inbox');
                Route::get('/inbox/unread-count', [ConversationController::class, 'unreadCount'])->middleware('module:inbox');
                Route::post('/conversations/start', [ConversationController::class, 'start'])->middleware('throttle:send')->middleware('module:inbox.create');
                Route::patch('/conversations/{conversation}/assign', [ConversationController::class, 'assign'])->middleware(['module:inbox.assign', 'role:owner']);
                Route::middleware('conversation.access')->group(function () {
                    try {
                        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->middleware('module:inbox');
                        Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy'])->middleware('module:inbox.delete');
                        Route::post('/conversations/{conversation}/read', [ConversationController::class, 'markRead'])->middleware('module:inbox.edit');
                        Route::post('/conversations/{conversation}/typing', [ConversationController::class, 'typing'])->middleware(['module:inbox.send', 'throttle:30,1,typing']);
                        Route::post('/conversations/{conversation}/ai-autoreply', [AiController::class, 'updateAutoreply'])->middleware(['throttle:send'])->middleware('module:inbox.manage');
                        Route::patch('/conversations/{conversation}/status', [ConversationController::class, 'updateStatus'])->middleware('module:inbox.edit');
                        Route::get('/conversations/{conversation}/notes', [ConversationNoteController::class, 'index'])->middleware('module:inbox');
                        Route::post('/conversations/{conversation}/notes', [ConversationNoteController::class, 'store'])->middleware('module:inbox.create');
                        Route::delete('/conversations/{conversation}/notes/{note}', [ConversationNoteController::class, 'destroy'])->middleware('module:inbox.delete');
                        Route::get('/conversations/{conversation}/automation', [\App\Http\Controllers\Api\AutomationController::class, 'inboxStatus'])
                    ->middleware(['module:inbox', 'conversation.access']);
                Route::get('/conversations/{conversation}/messages', [MessageController::class, 'index'])->middleware('module:inbox')->middleware('conversation.access');
                        Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store'])->middleware('throttle:send')->middleware('module:inbox.send')->middleware('conversation.access');
                    } catch (Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
                Route::delete('/messages/{message}', [MessageController::class, 'destroy'])->middleware('module:inbox.delete')->middleware('conversation.access');
                Route::get('/messages/{message}/media', [MessageController::class, 'media'])->middleware('module:inbox')->middleware('conversation.access');
                Route::post('/messages/{message}/react', [MessageController::class, 'react'])->middleware('throttle:send')->middleware('module:inbox.send')->middleware('conversation.access');

                Route::get('/agents', [ConversationController::class, 'agents'])->middleware('module:inbox,ai_agents');
                Route::get('/quick-replies', [QuickReplyController::class, 'index'])->middleware('module:workspace,inbox');
                Route::post('/quick-replies', [QuickReplyController::class, 'store'])->middleware('module:workspace.create');
                Route::patch('/quick-replies/{quick_reply}', [QuickReplyController::class, 'update'])->middleware('module:workspace.edit');
                Route::delete('/quick-replies/{quick_reply}', [QuickReplyController::class, 'destroy'])->middleware('module:workspace.delete');

                Route::get('/notifications', [NotificationController::class, 'index'])->middleware('module:notifications');
                Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->middleware('module:notifications');
                Route::get('/notifications/browser-events', [NotificationController::class, 'browserEvents'])->middleware('module:notifications,inbox');
                Route::get('/notifications/popup-events', [NotificationController::class, 'popupEvents'])->middleware('module:notifications,inbox');
                Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->middleware('module:notifications.edit');
                Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->middleware('module:notifications.edit');

                Route::get('/ai/config', [AiController::class, 'config'])->middleware('module:ai_agents,inbox');
                Route::post('/ai/playground', [AiController::class, 'playground'])->middleware('throttle:ai')->middleware('module:ai_agents.manage');
                Route::post('/ai/draft', [AiController::class, 'draft'])->middleware('throttle:ai')->middleware('module:inbox.send');
                Route::get('/ai/knowledge', [AiController::class, 'knowledge'])->middleware('module:ai_agents');

                Route::prefix('api-reports')->middleware(['module:settings', 'role:owner'])->controller(ApiMessageReportController::class)->group(function () {
                    try {
                        Route::get('/', 'index');
                        Route::get('/options', 'options');
                        Route::get('/export', 'export')->middleware('module:settings.export');
                    } catch (Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
                Route::get('/api-keys/options', [ApiKeyIntegrationController::class, 'options'])->middleware('module:settings')->middleware('role:owner');
                Route::get('/admin-enquiry-form', [AdminEnquiryController::class, 'index'])->middleware(['module:settings', 'role:owner']);
                Route::put('/admin-enquiry-form', [AdminEnquiryController::class, 'update'])->middleware(['module:settings.manage', 'role:owner']);
                Route::get('/api-keys', [ApiKeyController::class, 'index'])->middleware('module:settings')->middleware('role:owner');
                Route::post('/api-keys', [ApiKeyController::class, 'store'])->middleware('module:settings.create')->middleware('role:owner');
                Route::get('/api-keys/{apiKey}/mappings', [ApiKeyIntegrationController::class, 'mappings'])->middleware('module:settings')->middleware('role:owner');
                Route::post('/api-keys/{apiKey}/mappings', [ApiKeyIntegrationController::class, 'storeMapping'])->middleware('module:settings.create')->middleware('role:owner');
                Route::patch('/api-keys/{apiKey}/mappings/{mapping}', [ApiKeyIntegrationController::class, 'updateMapping'])->middleware('module:settings.edit')->middleware('role:owner');
                Route::delete('/api-keys/{apiKey}/mappings/{mapping}', [ApiKeyIntegrationController::class, 'destroyMapping'])->middleware('module:settings.delete')->middleware('role:owner');
                Route::get('/api-keys/{apiKey}/enquiries/{message}', [ApiKeyIntegrationController::class, 'enquiryStatus'])
                    ->whereNumber('message')->middleware(['module:settings', 'role:owner']);
                Route::get('/api-keys/{apiKey}/logs', [ApiKeyIntegrationController::class, 'logs'])->middleware('module:settings')->middleware('role:owner');
                Route::post('/api-keys/{apiKey}/test', ApiIntegrationTestController::class)->middleware(['throttle:send', 'module:settings.manage', 'role:owner']);
                Route::patch('/api-keys/{apiKey}', [ApiKeyController::class, 'update'])->middleware('module:settings.edit')->middleware('role:owner');
                Route::post('/api-keys/{apiKey}/rotate', [ApiKeyController::class, 'rotate'])->middleware(['module:settings.edit', 'role:owner', 'throttle:6,1']);
                Route::delete('/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->middleware('module:settings.delete')->middleware('role:owner');
                Route::post('/ai/config', [AiController::class, 'saveConfig'])->middleware('module:ai_agents.edit')->middleware('role:owner');
                Route::delete('/ai/config', [AiController::class, 'deleteConfig'])->middleware('module:ai_agents.delete')->middleware('role:owner');
                Route::post('/ai/test', [AiController::class, 'testConfig'])->middleware('throttle:ai')->middleware('module:ai_agents.manage')->middleware('role:owner');
                Route::get('/ai/usage', [AiController::class, 'usage'])->middleware('module:ai_agents');
                Route::post('/ai/knowledge', [AiController::class, 'storeKnowledge'])->middleware('module:ai_agents.create');
                Route::patch('/ai/knowledge/{document}', [AiController::class, 'updateKnowledge'])->middleware('module:ai_agents.edit');
                Route::delete('/ai/knowledge/{document}', [AiController::class, 'deleteKnowledge'])->middleware('module:ai_agents.delete');
                Route::post('/ai/knowledge/reindex', [AiController::class, 'reindexKnowledge'])->middleware('module:ai_agents.manage');

                Route::get('/broadcasts/options', [BroadcastController::class, 'options'])->middleware('module:broadcasts');
                Route::post('/broadcasts/preview', [BroadcastController::class, 'preview'])->middleware('module:broadcasts');
                Route::post('/broadcasts/rejected-rows', [BroadcastController::class, 'rejectedRows'])->middleware('module:broadcasts');
                Route::get('/broadcasts', [BroadcastController::class, 'index'])->middleware('module:broadcasts');
                Route::post('/broadcasts', [BroadcastController::class, 'store'])->middleware('throttle:send')->middleware('module:broadcasts.create');
                Route::get('/broadcasts/{broadcast}', [BroadcastController::class, 'show'])->middleware('module:broadcasts');
                Route::get('/broadcasts/{broadcast}/progress', [BroadcastController::class, 'progress'])->middleware('module:broadcasts');
                Route::get('/broadcasts/{broadcast}/export', [BroadcastController::class, 'export'])->middleware('module:broadcasts.export');
                Route::post('/broadcasts/{broadcast}/send', [BroadcastController::class, 'send'])->middleware('throttle:send')->middleware('module:broadcasts.send');
                Route::post('/broadcasts/{broadcast}/pause', [BroadcastController::class, 'pause'])->middleware('module:broadcasts.send');
                Route::post('/broadcasts/{broadcast}/resume-campaign', [BroadcastController::class, 'resumeCampaign'])->middleware('throttle:send')->middleware('module:broadcasts.send');
                Route::post('/broadcasts/{broadcast}/cancel', [BroadcastController::class, 'cancel'])->middleware('module:broadcasts.send');
                Route::post('/broadcasts/{broadcast}/resume', [BroadcastController::class, 'resume'])->middleware('throttle:send')->middleware('module:broadcasts.send');
                Route::post('/broadcasts/{broadcast}/retry-pending', [BroadcastController::class, 'retryPending'])->middleware('throttle:send')->middleware('module:broadcasts.send');
                Route::delete('/broadcasts/{broadcast}', [BroadcastController::class, 'destroy'])->middleware('module:broadcasts.delete');

                Route::prefix('dashboard')->group(function () {
                    try {
                        Route::get('/overview', [DashboardController::class, 'overview'])->middleware('module:dashboard');
                        Route::get('/hourly-volume', [DashboardController::class, 'hourlyVolume'])->middleware('module:dashboard');
                    } catch (Throwable $unexpectedError) {
                        BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });

                Route::get('/reports/template-sends', [\App\Http\Controllers\Api\TemplateSendReportController::class, 'index'])
                    ->middleware(['module:reports', 'role:owner']);
                Route::get('/reports/overview', [ReportController::class, 'overview'])->middleware('module:reports');
                Route::get('/reports/agents', [ReportController::class, 'agents'])->middleware('module:reports');
                Route::get('/reports/trend', [ReportController::class, 'trend'])->middleware('module:reports');

                Route::get('/whatsapp/config', [WhatsappController::class, 'getConfig'])->middleware('module:settings');
                Route::get('/whatsapp/config/verify-registration', [WhatsappController::class, 'verifyRegistration'])->middleware('throttle:ai')->middleware('module:settings.manage');
                Route::get('/whatsapp/health', [WhatsappController::class, 'health'])->middleware('module:settings');
                Route::get('/whatsapp/template-contacts', [TemplateController::class, 'contacts'])->middleware('module:templates');
                Route::get('/whatsapp/templates', [TemplateController::class, 'index'])->middleware('module:templates,inbox');
                Route::get('/whatsapp/templates/{message_template}', [TemplateController::class, 'show'])->middleware('module:templates');
                Route::post('/whatsapp/templates/{message_template}/send', [TemplateController::class, 'send'])->middleware(['throttle:send'])->middleware('module:templates.send');

                Route::apiResource('roles', RoleController::class)->only(['index', 'store', 'update'])->middleware('role:owner')
                    ->middlewareFor('index', 'module:team')
                    ->middlewareFor('store', ['module:team.create', 'module:team.manage'])
                    ->middlewareFor('update', 'module:team.manage');
                Route::get('/users', [UserController::class, 'index'])->middleware('module:team');
                Route::post('/users', [UserController::class, 'store'])->middleware('module:team.create')->middleware('role:owner');
                Route::patch('/users/{user}', [UserController::class, 'update'])->middleware('module:team.edit')->middleware('role:owner');
                Route::post('/users/{user}/transfer-ownership', [UserController::class, 'transferOwnership'])->middleware('module:team.manage')->middleware('role:owner');

                Route::post('/whatsapp/config', [WhatsappController::class, 'saveConfig'])->middleware('module:settings.edit')->middleware('role:owner');
                Route::patch('/whatsapp/config/mirror-media', [WhatsappController::class, 'updateMirrorMedia'])->middleware('module:settings.edit')->middleware('role:owner');
                Route::post('/whatsapp/config/disconnect', [WhatsappController::class, 'disconnect'])->middleware('module:settings.manage')->middleware('role:owner');
                Route::post('/whatsapp/templates/sync', [TemplateController::class, 'sync'])->middleware('module:templates.manage');
                Route::post('/whatsapp/templates/media', [TemplateController::class, 'uploadMedia'])->middleware('module:templates.create,templates.edit');
                Route::post('/whatsapp/templates/{message_template}/header-media', [TemplateController::class, 'saveHeaderMedia'])->middleware('module:templates.edit');
                Route::get('/whatsapp/templates/{message_template}/preview', [TemplateController::class, 'preview'])->middleware('module:templates');
                Route::post('/whatsapp/templates/{message_template}/preview', [TemplateController::class, 'uploadPreview'])->middleware('module:templates.edit');
                Route::post('/whatsapp/templates', [TemplateController::class, 'store'])->middleware('module:templates.create');
                Route::patch('/whatsapp/templates/{message_template}', [TemplateController::class, 'update'])->middleware('module:templates.edit');
                Route::delete('/whatsapp/templates/{message_template}', [TemplateController::class, 'destroy'])->middleware('module:templates.delete');
                Route::post('/whatsapp/templates/{message_template}/submit', [TemplateController::class, 'submit'])->middleware('module:templates.manage');

            } catch (Throwable $unexpectedError) {
                BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        });
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
