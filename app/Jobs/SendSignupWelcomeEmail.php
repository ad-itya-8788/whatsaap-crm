<?php

namespace App\Jobs;

use App\Mail\SignupWelcomeMail;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendSignupWelcomeEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [30, 120];

    public function __construct(public int $userId) {}

    public function handle(): void
    {
        $accepted = DB::transaction(function (): bool {
            $user = User::query()->lockForUpdate()->find($this->userId);
            if (! $user?->is_active || $user->signup_terms_accepted_at === null || $user->signup_welcome_sent_at !== null) {
                return false;
            }

            if (in_array(config('mail.default'), ['log', 'array', null], true)) {
                throw new RuntimeException('Welcome email requires a delivery mail transport.');
            }

            try {
                $result = Mail::to($user->email)->sendNow(new SignupWelcomeMail($user->name));
            } catch (Throwable $error) {
                // Failed-job records can contain exception messages. Keep transport diagnostics private.
                Log::warning('signup.welcome.send_failed', [
                    'user_id' => $this->userId, 'exception_type' => $error::class, 'code' => (int) $error->getCode(),
                ]);
                throw new RuntimeException('Welcome email transport failed.');
            }

            if ($result === null) {
                throw new RuntimeException('Welcome email transport did not confirm acceptance.');
            }

            $user->forceFill(['signup_welcome_sent_at' => now()])->saveQuietly();

            return true;
        });

        if ($accepted) {
            Log::info('signup.welcome.accepted', ['user_id' => $this->userId]);
        }
    }

    public function failed(Throwable $error): void
    {
        Log::warning('signup.welcome.failed', ['user_id' => $this->userId, 'exception_type' => $error::class]);
    }
}
