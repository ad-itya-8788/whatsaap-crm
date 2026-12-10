<?php

// Ye file browser pages aur web routes ke liye hai.

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\AdminEnquiryPublicController;
use App\Http\Controllers\SignupVerificationController;
use App\Http\Controllers\WhatsAppOnboardingController;
use App\Http\Controllers\SeoController;
use App\Models\EnquiryTemplateMapping;
use App\Models\Role;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots.txt');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap.xml');

Route::prefix('enquiry/{owner}/{token}')->where(['owner' => '[1-9][0-9]{0,18}', 'token' => '[a-f0-9]{64}'])
    ->controller(AdminEnquiryPublicController::class)->group(function () {
        Route::get('/', 'show')->middleware('throttle:60,1')->name('admin-enquiry.public');
        Route::get('/types', 'types')->middleware('throttle:60,1');
        Route::post('/submit', 'submit')->middleware('throttle:25,1');
    });

Route::get('/', function (Request $request) {
    try {
        $user = $request->user();

        if ($user?->is_active && $user->isSuperAdmin()) {
            return redirect('/super-admin');
        }

        if ($user?->is_active && $user->requiresSignupVerification()) {
            return redirect()->route('verification.notice');
        }

        $module = $user?->allowedModules()[0] ?? null;

        if (! $user) {
            return Inertia::render('HomePage');
        }

        return redirect($user->is_active ? (Role::MODULES[$module]['path'] ?? '/dashboard') : '/login');
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});

Route::get('/login', function (Request $request) {
    try {
        if ($request->user()?->is_active && ! $request->boolean('reauth')) {
            return redirect('/');
        }

        return Inertia::render('LoginPage');
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
})->name('login');

Route::inertia('/features', 'FeaturesPage');
Route::inertia('/privacy-policy', 'PrivacyPolicyPage');
Route::inertia('/terms-and-conditions', 'TermsAndConditionsPage');
Route::inertia('/contact-us', 'ContactUsPage');

Route::get('/session/user', [AuthController::class, 'user'])
    ->middleware(['auth', 'active']);

Route::get('/register', function (Request $request) {
    try {
        if ($request->user()?->is_active) {
            return redirect('/');
        }

        return Inertia::render('RegisterPage');
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
})->name('register');

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/email/verify', [SignupVerificationController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verification-notification', [SignupVerificationController::class, 'resend'])->middleware('throttle:3,1');
});
Route::get('/email/verify/{id}/{hash}', [SignupVerificationController::class, 'verify'])
    ->whereNumber('id')->middleware(['signed:relative', 'throttle:10,1'])->name('verification.verify');

Route::middleware(['auth', 'active', 'account', 'role:owner', 'module:settings.edit'])
    ->prefix('/onboarding/whatsapp')->controller(WhatsAppOnboardingController::class)->group(function () {
        Route::get('/', 'show')->name('whatsapp.onboarding');
        Route::post('/attempt', 'attempt')->middleware('throttle:6,1')->block(90, 3);
        Route::post('/connect', 'connect')->middleware('throttle:6,1')->block(90, 3);
        Route::post('/skip', 'skip');
    });

Route::inertia('/forgot-password', 'ForgotPasswordPage');
Route::inertia('/reset-password', 'ResetPasswordPage')->name('password.reset');

Route::get('/signup', function (Request $request) {
    try {
        $token = $request->query('invite');

        return is_string($token) && $token !== ''
            ? Inertia::render('InviteJoinPage', ['inviteToken' => $token])
            : redirect()->route('register');
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});

Route::get('/join/{token}', fn (string $token) => Inertia::render('InviteJoinPage', [
    'inviteToken' => $token,
]));

Route::middleware(['auth', 'active', 'account'])->group(function () {
    try {
        Route::inertia('/dashboard', 'DashboardPage')->name('dashboard')->middleware('module:dashboard');
        Route::inertia('/inbox', 'ChatsPage')->middleware('module:inbox');
        Route::get('/chats', function (Request $request) {
            try {
                $query = array_filter([
                    'filter' => $request->query('filter'),
                    'c' => $request->query('c') ?: $request->query('conversation'),
                ], fn ($value) => is_string($value) && $value !== '');

                return redirect()->to('/inbox'.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
            } catch (Throwable $unexpectedError) {
                BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        })->middleware('module:inbox');
        Route::inertia('/notifications', 'NotificationsPage')->middleware('module:notifications');
        Route::inertia('/automations', 'AutomationsPage')->middleware('module:automations');
        Route::inertia('/message-queue', 'MessageQueuePage')->middleware('module:message_queue');
        Route::inertia('/broadcasts', 'BroadcastsPage')->middleware('module:broadcasts');
        Route::inertia('/broadcasts/new', 'BroadcastWizardPage')->middleware('module:broadcasts.create');
        Route::get('/broadcasts/{id}', fn (string $id) => Inertia::render('BroadcastDetailPage', ['id' => $id]))->middleware('module:broadcasts');
        Route::inertia('/agents', 'AgentsPage')->middleware('module:ai_agents');
        Route::inertia('/contacts', 'ContactsPage')->middleware('module:contacts');
        Route::inertia('/templates', 'TemplatesPage')->middleware('module:templates');
        Route::inertia('/templates/create', 'TemplatesPage', [
            'templateEditor' => 'create',
        ])->middleware('module:templates.create');
        Route::get('/templates/{templateId}/edit', fn (string $templateId) => Inertia::render('TemplatesPage', [
            'templateId' => $templateId,
        ]))->middleware('module:templates.edit');
        Route::inertia('/workspace', 'WorkspacePage')->middleware('module:workspace');
        Route::inertia('/reports', 'ReportsPage')->middleware('module:reports');
        Route::inertia('/team', 'TeamPage')->middleware('module:team');
        Route::inertia('/settings', 'SettingsPage')->middleware('module:settings');
        Route::inertia('/settings/api-integration', 'ApiIntegrationPage')
            ->middleware(['module:settings', 'role:owner'])->name('settings.api-integration');
        Route::inertia('/settings/admin-enquiry-form', 'AdminEnquiryFormPage')
            ->middleware(['module:settings', 'role:owner'])->name('settings.admin-enquiry-form');
        Route::get('/settings/template-mapping', function () {
            $mappings = EnquiryTemplateMapping::query()
                ->with(['apiKey:id,name', 'template:id,name,language,body_text'])
                ->orderBy('enquiry_type')
                ->orderBy('id')
                ->get()
                ->map(function (EnquiryTemplateMapping $mapping) {
                    $mapping->loadEffectiveTemplate();

                    return [
                        'id' => $mapping->id,
                        'enquiry_type' => $mapping->enquiry_type,
                        'template_name' => $mapping->template_name,
                        'template_language' => $mapping->template_language,
                        'template_body' => $mapping->template?->body_text,
                        'api_key_name' => $mapping->apiKey?->name,
                        'is_active' => $mapping->is_active,
                    ];
                });

            return Inertia::render('TemplateMappingPage', ['mappings' => $mappings]);
        })->middleware('module:settings')->name('settings.template-mapping');
    } catch (Throwable $unexpectedError) {
        BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
