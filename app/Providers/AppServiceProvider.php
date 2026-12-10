<?php

// Ye file app startup par model listeners aur rate limits register karna ke liye hai.

namespace App\Providers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\OutboundWebhookEvents;
use App\Support\BackendExceptionLog;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        try {
            //
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(function ($token, bool $valid): bool {
            if ($token->name === 'mobile-session') {
                return $valid && $token->expires_at !== null;
            }

            $minutes = config('sanctum.default_token_expiration');

            return $valid && (! $minutes || $token->created_at->gt(now()->subMinutes((int) $minutes)));
        });

        try {
            \Illuminate\Queue\Queue::createPayloadUsing(\App\Services\MessageQueueJobs::payload(...));
            Queue::before(function ($event): void {
                \App\Services\MessageQueueJobs::recordActivity($event->connectionName, $event->job->getQueue());
            });
            Queue::looping(function ($event): void {
                try {
                    $queueNames = array_filter(array_map('trim', explode(',', (string) $event->queue)));
                    foreach ($queueNames as $queueName) {
                        Cache::store('database')->put(
                            'queue-worker-heartbeat:'.$event->connectionName.':'.$queueName,
                            now()->timestamp,
                            now()->addSeconds(20),
                        );
                    }
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    Log::warning('queue.worker_heartbeat_failed', [
                        'exception_type' => $unexpectedError::class,
                    ]);
                }
            });

            $webhooks = app(OutboundWebhookEvents::class);
            Conversation::created($webhooks->conversationCreated(...));
            Message::created($webhooks->messageCreated(...));
            Message::updated($webhooks->messageUpdated(...));

            ResetPassword::createUrlUsing(function ($user, string $token): string {
                try {
                    return rtrim(config('app.url'), '/').route('password.reset', ['token' => $token, 'email' => $user->email], absolute: false);
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            VerifyEmail::createUrlUsing(fn (User $user): string => rtrim(config('app.url'), '/').URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes((int) config('auth.verification.expire', 60)),
                ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
                absolute: false,
            ));

            RateLimiter::for('login', function (Request $request) {
                try {
                    return Limit::perMinute(5)->by(
                        $request->ip().'|'.strtolower((string) $request->input('email'))
                    );
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            RateLimiter::for('register', function (Request $request) {
                try {
                    return Limit::perMinute(5)->by($request->ip());
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            RateLimiter::for('password-reset', function (Request $request) {
                try {
                    return Limit::perMinute(3)->by($request->ip());
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            RateLimiter::for('contact-import', fn (Request $request) =>
                Limit::perMinute(3)->by((string) \App\Support\AccountContext::ownerIdFor($request->user())));

            RateLimiter::for('automation', fn (Request $request) =>
                Limit::perMinute(60)->by((string) $request->user()?->id));

            RateLimiter::for('send', function (Request $request) {
                try {
                    return Limit::perMinute(30)->by(
                        $request->user()?->id ?: $request->ip()
                    );
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            RateLimiter::for('webhook', function (Request $request) {
                try {
                    // Meta sends bursts from a small set of IPs; a 429 here makes Meta
                    // retry with exponential backoff, delaying messages by tens of
                    // seconds. The X-Hub-Signature-256 check remains the real guard.
                    return Limit::perMinute(3000)->by($request->ip());
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });

            RateLimiter::for('ai', function (Request $request) {
                try {
                    return Limit::perMinute(20)->by(
                        $request->user()?->id ?: $request->ip()
                    );
                } catch (\Throwable $unexpectedError) {
                    BackendExceptionLog::write($unexpectedError, __METHOD__);
                    throw $unexpectedError;
                }
            });
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

}
