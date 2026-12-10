<?php

// Ye file Laravel startup, routes aur middleware ke liye hai.

use App\Http\Middleware\EnsureAccountAccess;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureConversationAccess;
use App\Http\Middleware\EnsureModuleAccess;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\StartStatefulApiSession;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            try {
                Route::middleware('web')->group(base_path('routes/super-admin.php'));
            } catch (\Throwable $unexpectedError) {
                \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                throw $unexpectedError;
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        try {
            $render = filter_var(env('RENDER', false), FILTER_VALIDATE_BOOL);
            $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_TRUSTED_PROXIES', '')))));
            if ($trustedProxies !== [] || $render) {
                $middleware->trustProxies(
                    at: $trustedProxies === [] ? '*' : $trustedProxies,
                    headers: Request::HEADER_X_FORWARDED_FOR
                        | Request::HEADER_X_FORWARDED_PROTO
                        | Request::HEADER_X_FORWARDED_PORT,
                );
            }

            $middleware->statefulApi();
            $middleware->api(replace: [EnsureFrontendRequestsAreStateful::class => StartStatefulApiSession::class]);
            $middleware->web(append: [HandleInertiaRequests::class]);
            $middleware->prependToPriorityList(
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                \App\Http\Middleware\AuthenticateApiKey::class,
            );
            $middleware->prependToPriorityList(
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                EnsureActiveUser::class,
            );
            $middleware->prependToPriorityList(
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                EnsureAccountAccess::class,
            );
            $middleware->prependToPriorityList(
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
                EnsureRole::class,
            );
            $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, EnsureModuleAccess::class);
            $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, EnsureSuperAdmin::class);
            $middleware->alias([
                'module' => EnsureModuleAccess::class,
                'active' => EnsureActiveUser::class,
                'account' => EnsureAccountAccess::class,
                'role' => EnsureRole::class,
                'conversation.access' => EnsureConversationAccess::class,
                'super_admin' => EnsureSuperAdmin::class,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->call(fn () => app(\App\Services\Automation\AutomationEngine::class)->expireDue())
            ->name('automation-expire-sessions')->everyMinute()->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\SuperAdmin\OrganizationReportFiles::class)->cleanup())
            ->name('organization-report-cleanup')->hourly()->withoutOverlapping();
        try {
            $schedule->call(function (): void {
                \Illuminate\Support\Facades\DB::table('whatsapp_webhook_events')->where('created_at', '<', now()->subDays(30))
                    ->select('id')->chunkById(500, fn ($events) => \Illuminate\Support\Facades\DB::table('whatsapp_webhook_events')
                        ->whereIn('id', $events->pluck('id'))->delete());
            })->name('prune-whatsapp-webhook-events')->daily();
            $schedule->command('broadcasts:dispatch-scheduled')
                ->everyMinute()
                ->withoutOverlapping();
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    })
    ->withExceptions(function (Exceptions $exceptions) {
        try {
            $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
            $exceptions->report(function (Throwable $error) {
                if ($error instanceof QueryException || app()->isProduction()) {
                    \App\Support\BackendExceptionLog::write($error, 'Laravel::report');

                    return false;
                }
            });
            $exceptions->render(function (ValidationException $error, Request $request) {
                try {
                    if ($request->is('api/v1/*')) {
                        return response()->json(['error' => [
                            'code' => 'bad_request', 'message' => $error->getMessage(), 'fields' => $error->errors(),
                        ]], 400);
                    }
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
            $exceptions->render(function (HttpExceptionInterface $error, Request $request) {
                try {
                    if ($request->is('api/v1/*') && $error->getStatusCode() === 404) {
                        return response()->json(['error' => ['code' => 'not_found', 'message' => 'The requested resource was not found.']], 404);
                    }
                } catch (\Throwable $unexpectedError) {
                    \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    })->create();
