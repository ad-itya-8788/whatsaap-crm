<?php

// Ye WhatsApp connection setup, status, health, registration verification aur inbound media settings handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveWhatsappConfigRequest;
use App\Exceptions\MetaApiException;
use App\Models\Broadcast;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use App\Support\AccountContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsappController extends Controller
{
    private const DUPLICATE_PHONE_MESSAGE = 'This WhatsApp number is already connected to another account. Please disconnect it from that account before connecting it here.';

    // WhatsApp setup ke dependencies leta hai.
    public function __construct(private MetaCloudApiService $meta) {}

    // WhatsApp business account ki details fetch karta hai.
    public function accountInformation(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'refresh' => ['sometimes', 'boolean'],
            ]);
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();

            if (! $config || $config->status !== 'connected') {
                return response()->json([
                    'configured' => $config !== null,
                    'connection_status' => 'disconnected',
                ]);
            }

            $cacheKey = $config->accountInformationCacheKey();
            $refresh = (bool) ($validated['refresh'] ?? false);
            $cachedValue = $refresh ? Cache::get($cacheKey) : null;
            $wasCached = ! $refresh && Cache::has($cacheKey);

            if ($refresh) {
                Cache::forget($cacheKey);
            }

            try {
                $information = Cache::flexible(
                    $cacheKey,
                    [240, 300],
                    fn () => $this->meta->fetchAccountInformation($config),
                );
            } catch (\Throwable $requestError) {
                if ($cachedValue !== null) {
                    Cache::put($cacheKey, $cachedValue, now()->addSeconds(300));
                }
                throw $requestError;
            }

            $fetchedAt = \Illuminate\Support\Carbon::parse($information['last_successful_sync'] ?? now());
            $age = now()->diffInSeconds($fetchedAt);
            $information['cache_status'] = $refresh || ! $wasCached
                ? 'live'
                : ($age >= 240 ? 'refreshing' : 'cached');
            $information['cache_age_seconds'] = $age;
            $displayPhoneNumber = data_get($information, 'phone.display_phone_number');
            if (is_string($displayPhoneNumber) && trim($displayPhoneNumber) !== '') {
                Cache::put($this->displayPhoneNumberCacheKey($config), trim($displayPhoneNumber), now()->addHours(6));
            }

            return response()->json($information);
        } catch (DecryptException $caughtException) {
            \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);

            return response()->json([
                'message' => 'The saved WhatsApp access token cannot be decrypted. Replace it in WhatsApp settings.',
            ], 422);
        } catch (MetaApiException $caughtException) {
            \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);

            return response()->json([
                'message' => $caughtException->getMessage(),
                'provider_code' => $caughtException->providerCode,
            ], $caughtException->httpStatus);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ka WhatsApp connection status deta hai.
    public function status(Request $request): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config) {
                return response()->json(['configured' => false, 'status' => 'disconnected']);
            }

            $canReadAccount = $request->user()?->hasPermission('dashboard', 'view');
            $account = $canReadAccount && $config->status === 'connected'
                ? Cache::get($config->accountInformationCacheKey())
                : null;

            return response()->json([
                'configured' => true,
                'status' => $config->status,
                'display_phone_number' => $this->cachedDisplayPhoneNumber($config),
                'business_name' => data_get($account, 'business_name')
                    ?: data_get($account, 'business.name')
                    ?: data_get($account, 'waba.name')
                    ?: data_get($account, 'phone.verified_name'),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ka WhatsApp setup fetch karta hai.
    public function getConfig(): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();

            if (! $config) {
                return response()->json([
                    'configured' => false,
                    'status' => 'disconnected',
                    'connection_status' => 'disconnected',
                    'webhook_url' => url('/api/whatsapp/webhook'),
                ]);
            }

            $displayPhoneNumber = $this->cachedDisplayPhoneNumber($config);

            return response()->json([
                'configured' => true,
                'status' => $config->status,
                'connection_status' => $config->status,
                'phone_number_id' => $config->phone_number_id,
                'display_phone_number' => $displayPhoneNumber,
                'waba_id' => $config->waba_id,
                'connected_at' => $config->connected_at,
                'registered_at' => $config->registered_at,
                'subscribed_apps_at' => $config->subscribed_apps_at,
                'mirror_inbound_media' => $config->mirror_inbound_media !== false,
                'last_registration_error' => $config->last_registration_error,
                'has_access_token' => ! empty($config->getRawOriginal('access_token')),
                'has_verify_token' => ! empty($config->getRawOriginal('verify_token')),
                'webhook_url' => url('/api/whatsapp/webhook'),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ki WhatsApp configuration save karta hai.
    public function saveConfig(SaveWhatsappConfigRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();
            $ownerId = (int) AccountContext::currentOwnerId();

            return Cache::lock('whatsapp-config-owner:'.$ownerId, 300)->block(5, fn () =>
                Cache::lock('whatsapp-config-phone:'.$data['phone_number_id'], 300)->block(5, fn () =>
                    $this->saveConfigData($data, $ownerId)));
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'A WhatsApp connection change is already in progress. Please wait and try again.',
            ], 409);
        } catch (UniqueConstraintViolationException $constraintError) {
            if ($this->isPhoneNumberIdConflict($constraintError)) {
                return response()->json([
                    'message' => self::DUPLICATE_PHONE_MESSAGE,
                    'errors' => ['phone_number_id' => [self::DUPLICATE_PHONE_MESSAGE]],
                ], 409);
            }

            return response()->json([
                'message' => 'The WhatsApp configuration changed while saving. Refresh the page and try again.',
            ], 409);
        } catch (DecryptException $caughtException) {
            return response()->json([
                'message' => 'The saved access token cannot be read. Enter a new access token and try again.',
                'errors' => ['access_token' => ['The saved token is unreadable. Enter a new access token.']],
            ], 422);
        } catch (\Throwable $unexpectedError) {
            Log::error('whatsapp.config.save_failed', [
                'owner_id' => AccountContext::currentOwnerId(),
                'exception_type' => $unexpectedError::class,
            ]);

            return response()->json([
                'message' => 'WhatsApp configuration could not be saved. Check the connection and try again.',
            ], 500);
        }
    }

    // Validated WhatsApp configuration database mein save karta hai.
    private function saveConfigData(array $data, int $ownerId): JsonResponse
    {
        $config = WhatsappConfig::query()->where('owner_id', $ownerId)->latest('id')->first();
        $wasConfigured = $config !== null;
        if ($this->phoneNumberBelongsToAnotherOwner($ownerId, $data['phone_number_id'])) {
            return response()->json([
                'message' => self::DUPLICATE_PHONE_MESSAGE,
                'errors' => ['phone_number_id' => [self::DUPLICATE_PHONE_MESSAGE]],
            ], 409);
        }

        $oldAccountInfoKey = $config?->accountInformationCacheKey();
        $oldDisplayPhoneKey = $config && $config->phone_number_id
            ? $this->displayPhoneNumberCacheKey($config)
            : null;
        $config ??= new WhatsappConfig;
        $sameNumber = (string) $config->phone_number_id === (string) $data['phone_number_id'];
        if (! empty($data['access_token'])) {
            $config->access_token = trim($data['access_token']);
        }
        if (! $config->access_token) {
            return response()->json([
                'message' => 'An access token is required to connect WhatsApp.',
                'errors' => ['access_token' => ['Enter a WhatsApp Cloud API access token.']],
            ], 422);
        }

        $config->owner_id = $ownerId;
        $config->phone_number_id = $data['phone_number_id'];
        $config->waba_id = array_key_exists('waba_id', $data) && $data['waba_id'] !== ''
            ? $data['waba_id']
            : $config->waba_id;
        if (! $config->waba_id) {
            return response()->json([
                'message' => 'A WhatsApp Business Account ID is required.',
                'errors' => ['waba_id' => ['Enter the WhatsApp Business Account ID that owns this phone number.']],
            ], 422);
        }
        if (! empty($data['verify_token'])) {
            $config->verify_token = $data['verify_token'];
        }

        $error = $this->meta->verifyPhoneNumber($config);
        if ($error) {
            return response()->json([
                'message' => 'WhatsApp credentials could not be verified: '.$error,
                'errors' => [
                    'phone_number_id' => ['Verify that this Phone Number ID belongs to the supplied access token.'],
                    'access_token' => ['Check that the token is valid and has WhatsApp permissions.'],
                ],
            ], 422);
        }

        if ($error = $this->meta->verifyWabaPhoneNumber($config)) {
            return response()->json([
                'message' => 'WhatsApp account could not be verified: '.$error,
                'errors' => ['waba_id' => [$error]],
            ], 422);
        }

        $pin = $data['pin'] ?? null;
        $registeredAt = $sameNumber ? $config->registered_at : null;
        $registrationError = null;
        if ($pin) {
            $registrationError = $this->meta->registerPhoneNumber($config, $pin);
            $registeredAt = $registrationError ? null : now();
        }

        if ($error = $this->meta->subscribeApp($config)) {
            return response()->json([
                'message' => 'WhatsApp app could not subscribe to the WABA: '.$error,
                'errors' => ['waba_id' => [$error]],
            ], 422);
        }

        $saved = DB::transaction(function () use ($config, $ownerId, $registrationError, $registeredAt, $oldAccountInfoKey, $oldDisplayPhoneKey): bool {
            if ($this->phoneNumberBelongsToAnotherOwner($ownerId, (string) $config->phone_number_id)) {
                return false;
            }
            $current = WhatsappConfig::query()
                ->where('owner_id', $ownerId)
                ->lockForUpdate()
                ->first();
            $target = $current ?? new WhatsappConfig;
            $target->fill([
                'owner_id' => $ownerId,
                'phone_number_id' => $config->phone_number_id,
                'waba_id' => $config->waba_id,
                'access_token' => $config->access_token,
                'verify_token' => $config->verify_token,
                'status' => $registrationError ? 'disconnected' : 'connected',
                'connected_at' => $registrationError ? null : now(),
                'registered_at' => $registeredAt,
                'last_registration_error' => $registrationError,
                'subscribed_apps_at' => now(),
            ])->save();
            $savedConfig = clone $target;
            DB::afterCommit(function () use ($savedConfig, $oldAccountInfoKey, $oldDisplayPhoneKey): void {
                try {
                    Cache::forget($savedConfig->accountInformationCacheKey());
                    Cache::forget($this->displayPhoneNumberCacheKey($savedConfig));
                    if ($oldAccountInfoKey) {
                        Cache::forget($oldAccountInfoKey);
                    }
                    if ($oldDisplayPhoneKey) {
                        Cache::forget($oldDisplayPhoneKey);
                    }
                } catch (\Throwable $cacheError) {
                    Log::warning('whatsapp.config.cache_invalidation_failed', [
                        'owner_id' => $savedConfig->owner_id,
                        'exception_type' => $cacheError::class,
                    ]);
                }
            });

            return true;
        });
        if (! $saved) {
            return response()->json([
                'message' => self::DUPLICATE_PHONE_MESSAGE,
                'errors' => ['phone_number_id' => [self::DUPLICATE_PHONE_MESSAGE]],
            ], 409);
        }

        $responseConfig = WhatsappConfig::query()->where('owner_id', $ownerId)->firstOrFail();
        $success = $registrationError === null;

        return response()->json([
            'configured' => true,
            'status' => $responseConfig->status,
            'connection_status' => $responseConfig->status,
            'phone_number_id' => $responseConfig->phone_number_id,
            'waba_id' => $responseConfig->waba_id,
            'connected_at' => $responseConfig->connected_at,
            'registered_at' => $responseConfig->registered_at,
            'subscribed_apps_at' => $responseConfig->subscribed_apps_at,
            'has_access_token' => true,
            'has_verify_token' => ! empty($responseConfig->getRawOriginal('verify_token')),
            'webhook_url' => url('/api/whatsapp/webhook'),
            'success' => $success,
            'registration_skipped' => $registeredAt === null && $pin === null,
            'message' => $success
                ? ($wasConfigured ? 'WhatsApp configuration updated successfully.' : 'WhatsApp account connected successfully.')
                : $registrationError,
        ]);
    }

    // Phone number ID dusre workspace se linked hai ya nahi check karta hai.
    private function phoneNumberBelongsToAnotherOwner(int $ownerId, string $phoneNumberId): bool
    {
        return WhatsappConfig::withoutGlobalScope('account')
            ->where('phone_number_id', $phoneNumberId)
            ->where('owner_id', '!=', $ownerId)
            ->exists();
    }

    // Phone number ID ka database conflict pehchanta hai.
    private function isPhoneNumberIdConflict(UniqueConstraintViolationException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'whatsapp_configs_phone_number_unique')
            || str_contains($message, 'whatsapp_configs.phone_number_id');
    }

    // Meta par phone registration verify karta hai.
    public function verifyRegistration(): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            if (! $config) {
                return response()->json([
                    'live' => false,
                    'checks' => ['config_exists' => false],
                    'errors' => ['WhatsApp is not configured.'],
                ]);
            }

            try {
                $hasToken = (bool) $config->access_token;
            } catch (DecryptException $caughtException) {
                \App\Support\BackendExceptionLog::write($caughtException, __METHOD__);
                $hasToken = false;
            }

            if (! $hasToken) {
                return response()->json([
                    'live' => false,
                    'checks' => ['config_exists' => true, 'token_decryptable' => false],
                    'errors' => ['The saved access token is missing or unreadable.'],
                ]);
            }

            $phoneError = $this->meta->verifyPhoneNumber($config);
            $subscriptionError = $this->meta->verifyAppSubscription($config);
            $registered = $config->registered_at !== null;

            return response()->json([
                'live' => $config->status === 'connected' && ! $phoneError && ! $subscriptionError && $registered,
                'checks' => [
                    'config_exists' => true,
                    'token_decryptable' => true,
                    'phone_metadata_ok' => $phoneError === null,
                    'waba_subscribed_to_app' => $config->waba_id ? $subscriptionError === null : null,
                    'locally_marked_registered' => $registered,
                ],
                'errors' => array_values(array_filter([$phoneError, $subscriptionError, $config->last_registration_error])),
                'registered_at' => $config->registered_at,
                'subscribed_apps_at' => $config->subscribed_apps_at,
                'last_registration_error' => $config->last_registration_error,
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Inbound media copy karne ki setting update karta hai.
    public function updateMirrorMedia(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['mirror_inbound_media' => ['required', 'boolean']]);
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->firstOrFail();
            $config->update($data);

            return response()->json(['mirror_inbound_media' => $config->mirror_inbound_media]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Workspace ka WhatsApp connection disconnect karta hai.
    public function disconnect(): JsonResponse
    {
        try {
            $ownerId = (int) AccountContext::currentOwnerId();

            return Cache::lock('whatsapp-config-owner:'.$ownerId, 300)->block(5, function () use ($ownerId): JsonResponse {
                $config = WhatsappConfig::query()->where('owner_id', $ownerId)->first();
                if (! $config) {
                    return response()->json(['ok' => true, 'status' => 'disconnected']);
                }

                return Cache::lock('whatsapp-config-phone:'.$config->phone_number_id, 300)->block(5, function () use ($ownerId, $config): JsonResponse {
                    DB::transaction(function () use ($ownerId, $config): void {
                        $current = WhatsappConfig::query()
                            ->where('owner_id', $ownerId)
                            ->whereKey($config->id)
                            ->lockForUpdate()
                            ->first();
                        if (! $current) {
                            return;
                        }

                        $accountInfoKey = $current->accountInformationCacheKey();
                        $displayPhoneKey = $this->displayPhoneNumberCacheKey($current);
                        Broadcast::query()
                            ->where('owner_id', $ownerId)
                            ->whereIn('status', ['queued', 'sending'])
                            ->update([
                                'status' => 'paused',
                                'last_error' => 'Paused because the WhatsApp account was disconnected. Reconnect it before resuming this campaign.',
                                'updated_at' => now(),
                            ]);
                        $current->delete();
                        DB::afterCommit(function () use ($accountInfoKey, $displayPhoneKey, $ownerId): void {
                            try {
                                Cache::forget($accountInfoKey);
                                Cache::forget($displayPhoneKey);
                            } catch (\Throwable $cacheError) {
                                Log::warning('whatsapp.config.disconnect_cache_invalidation_failed', [
                                    'owner_id' => $ownerId,
                                    'exception_type' => $cacheError::class,
                                ]);
                            }
                        });
                    });

                    return response()->json(['ok' => true, 'status' => 'disconnected']);
                });
            });
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'A WhatsApp operation is still in progress. Please wait and try disconnecting again.',
            ], 409);
        } catch (\Throwable $unexpectedError) {
            Log::error('whatsapp.config.disconnect_failed', [
                'owner_id' => AccountContext::currentOwnerId(),
                'exception_type' => $unexpectedError::class,
            ]);

            return response()->json([
                'message' => 'WhatsApp could not be disconnected. Please try again.',
            ], 500);
        }
    }

    // WhatsApp connection ki health check karta hai.
    public function health(): JsonResponse
    {
        try {
            $config = WhatsappConfig::query()->where('owner_id', AccountContext::currentOwnerId())->latest('id')->first();
            $error = $config?->last_registration_error;

            return response()->json([
                'status' => $config?->status === 'connected' && ! $error ? 'connected' : 'disconnected',
                'phone_number_id' => $config?->phone_number_id,
                'connected_at' => $config?->connected_at,
                'message' => $error,
                'checked_at' => now(),
            ]);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // Meta ka display phone number cache se fetch karta hai.
    private function cachedDisplayPhoneNumber(WhatsappConfig $config): ?string
    {
        try {
            $cacheKey = $this->displayPhoneNumberCacheKey($config);
            $cached = Cache::get($cacheKey);

            if (is_string($cached)) {
                return $cached !== '' ? $cached : null;
            }
            return null;
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            Log::warning('whatsapp.display_phone_cache_unavailable', [
                'owner_id' => $config->owner_id,
                'exception_type' => $unexpectedError::class,
            ]);

            return null;
        }
    }

    // Display phone number ke liye workspace cache key banata hai.
    private function displayPhoneNumberCacheKey(WhatsappConfig $config): string
    {
        try {
            return 'whatsapp.display_phone_number.'.hash('sha256', $config->owner_id.'|'.$config->phone_number_id);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
