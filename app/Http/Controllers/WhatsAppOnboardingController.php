<?php

// Ye workspace ko Meta Embedded Signup se WhatsApp ke saath connect karta hai.

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

class WhatsAppOnboardingController extends Controller
{
    private const ATTEMPT = 'meta.embedded_signup';
    private const DUPLICATE_PHONE_MESSAGE = 'This WhatsApp number is already connected to another account. Please disconnect it from that account before connecting it here.';

    // WhatsApp embedded signup page dikhata hai.
    public function show()
    {
        $config = WhatsappConfig::query()->first(['status', 'waba_id', 'phone_number_id', 'connected_at']);

        return Inertia::render('WhatsAppOnboardingPage', [
            'connection' => $config,
            'meta' => $this->configured() ? [
                'appId' => (string) config('services.whatsapp.app_id'),
                'configId' => (string) config('services.whatsapp.embedded_signup_config_id'),
                'version' => config('services.whatsapp.api_version'),
            ] : null,
        ])->toResponse(request())->header('Cache-Control', 'private, no-store');
    }

    // Setup attempt ka nonce session mein save karta hai.
    public function attempt(Request $request)
    {
        abort_unless($this->configured(), 503, 'Embedded Signup is not configured.');
        $nonce = Str::random(64);
        $request->session()->put(self::ATTEMPT, [
            'nonce' => $nonce,
            'owner_id' => $request->user()->id,
            'expires' => now()->addMinutes(20)->timestamp,
        ]);

        return response()->json(['nonce' => $nonce])->header('Cache-Control', 'private, no-store');
    }

    // Embedded Signup attempt validate karke Meta connection setup shuru karta hai.
    public function connect(Request $request, MetaCloudApiService $meta)
    {
        abort_unless($this->configured(), 503, 'Embedded Signup is not configured.');
        abort_unless($request->expectsJson(), 406);
        $data = $request->validate([
            'nonce' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:4096'],
            'waba_id' => ['required', 'string', 'regex:/\A[0-9]{1,25}\z/'],
            'phone_number_id' => ['required', 'string', 'regex:/\A[0-9]{1,25}\z/'],
        ]);

        $owner = $request->user();
        $attempt = $request->session()->get(self::ATTEMPT);
        abort_unless($attempt && $attempt['owner_id'] === $owner->id && $attempt['expires'] >= now()->timestamp
            && hash_equals($attempt['nonce'], $data['nonce']), 422, 'This connection attempt expired. Start again.');
        $request->session()->forget(self::ATTEMPT);

        try {
            return Cache::lock('whatsapp-config-owner:'.$owner->id, 300)->block(5, fn () =>
                Cache::lock('whatsapp-config-phone:'.$data['phone_number_id'], 300)->block(5, fn () =>
                    $this->complete($meta, $owner, $data)));

        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'A WhatsApp connection change is already in progress. Please wait and try again.',
            ], 409);
        } catch (UniqueConstraintViolationException $constraintError) {
            $message = strtolower($constraintError->getMessage());
            $duplicate = str_contains($message, 'whatsapp_configs_phone_number_unique')
                || str_contains($message, 'whatsapp_configs.phone_number_id');

            return response()->json([
                'message' => $duplicate
                    ? self::DUPLICATE_PHONE_MESSAGE
                    : 'The WhatsApp configuration changed while connecting. Refresh and try again.',
            ], 409);
        }
    }

    // Meta code exchange karke WhatsApp configuration aur signup completion save karta hai.
    private function complete(MetaCloudApiService $meta, User $owner, array $data)
    {
        $this->ensureAvailable($owner, $data['phone_number_id']);
        $current = WhatsappConfig::query()->first();
        $original = $current?->getRawOriginal();

        $token = $meta->exchangeEmbeddedSignupCode($data['code']);
        abort_unless($token, 422, 'Meta could not exchange this authorization code. Start a new signup attempt.');

        $candidate = new WhatsappConfig([
            'owner_id' => $owner->id,
            'phone_number_id' => $data['phone_number_id'],
            'waba_id' => $data['waba_id'],
            'access_token' => $token,
        ]);
        $phone = $meta->embeddedSignupPhone($candidate);
        abort_unless($phone, 422, 'Meta did not authorize this number and account with the required WhatsApp permissions.');

        abort_if($meta->subscribeApp($candidate) !== null || $meta->verifyAppSubscription($candidate) !== null, 422, 'Could not subscribe the app to this WhatsApp account. Check the Meta app setup.');
        $registered = strtoupper((string) ($phone['platform_type'] ?? '')) === 'CLOUD_API'
            && strtoupper((string) ($phone['status'] ?? '')) === 'CONNECTED';
        if (! $registered) {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            abort_if($meta->registerPhoneNumber($candidate, $pin) !== null, 422, 'Meta could not register this phone number. Check its registration status in WhatsApp Manager.');
        }

        DB::transaction(function () use ($owner, $candidate, $original): void {
            $account = User::query()->lockForUpdate()->findOrFail($owner->id);
            abort_unless($account->is_active && $account->isOwner() && ! $account->requiresSignupVerification(), 403);
            $existing = WhatsappConfig::query()->lockForUpdate()->first();
            abort_unless($existing?->getRawOriginal() === $original, 409, 'The connection changed while you were signing up. Refresh and try again.');
            $this->ensureAvailable($owner, $candidate->phone_number_id);

            $connection = $existing ?? new WhatsappConfig;
            $connection->fill([
                'owner_id' => $owner->id,
                'phone_number_id' => $candidate->phone_number_id,
                'waba_id' => $candidate->waba_id,
                'access_token' => $candidate->access_token,
                'verify_token' => config('services.whatsapp.verify_token'),
                'status' => 'connected',
                'connected_at' => now(),
                'registered_at' => now(),
                'subscribed_apps_at' => now(),
                'last_registration_error' => null,
            ])->save();
            DB::afterCommit(fn () => Cache::forget($connection->accountInformationCacheKey()));
            if ($account->signup_terms_accepted_at && ! $account->signup_completed_at) {
                $account->forceFill(['signup_completed_at' => now()])->save();
            }
        });

        return response()->json([
            'status' => 'connected',
            'display_phone_number' => $phone['display_phone_number'] ?? null,
            'verified_name' => $phone['verified_name'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    // WhatsApp number dusre workspace se linked hai ya nahi check karta hai.
    private function ensureAvailable(User $owner, string $phone): void
    {
        abort_if(WhatsappConfig::withoutGlobalScope('account')->where('phone_number_id', $phone)
            ->where('owner_id', '!=', $owner->id)->exists(), 409, self::DUPLICATE_PHONE_MESSAGE);
    }

    // WhatsApp setup skip karke signup complete karta hai.
    public function skip(Request $request)
    {
        $owner = $request->user();
        if ($owner->signup_terms_accepted_at && ! $owner->signup_completed_at) {
            $owner->forceFill(['signup_completed_at' => now()])->save();
        }
        $request->session()->forget(self::ATTEMPT);

        return response()->noContent();
    }

    // Embedded signup ke required configuration values check karta hai.
    private function configured(): bool
    {
        foreach (['app_id', 'app_secret', 'embedded_signup_config_id', 'verify_token'] as $key) {
            if (! filled(config("services.whatsapp.{$key}"))) {
                return false;
            }
        }

        return true;
    }
}
