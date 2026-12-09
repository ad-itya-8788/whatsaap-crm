<?php

// Ye file messages, media, templates aur read receipts ke liye Meta API calls ke liye hai.

namespace App\Services;

use App\Exceptions\MetaApiException;
use App\Models\WhatsappConfig;
use App\Support\BackendExceptionLog;
use App\Support\WhatsappMedia;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaCloudApiService
{
    private const TEMPLATE_FIELDS = 'id,name,language,status,category,components,quality_score,rejected_reason,parameter_format';

    public function fetchAccountInformation(WhatsappConfig $config): array
    {
        try {
            $accessToken = $config->access_token;
            if (! $accessToken || ! $config->phone_number_id) {
                throw new MetaApiException('WhatsApp account credentials are incomplete.', 422);
            }

            $errors = [];
            $phoneFields = 'id,display_phone_number,verified_name,quality_rating,status,name_status,code_verification_status';
            $phone = $this->requestAccountInformation(
                $config,
                $accessToken,
                $config->phone_number_id,
                ['fields' => $phoneFields],
                $errors,
                'phone',
            );

            if (! $phone) {
                $phoneError = $errors['phone'] ?? [];
                if (($phoneError['http_status'] ?? null) !== 400 && ($phoneError['code'] ?? null) !== 100) {
                    throw new MetaApiException(
                        'Meta could not verify access to the configured phone number. Check the token, permissions, and Phone Number ID.',
                        (int) ($phoneError['http_status'] ?? 502),
                        false,
                        isset($phoneError['code']) ? (int) $phoneError['code'] : null,
                    );
                }

                $phone = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $config->phone_number_id,
                    ['fields' => 'id,display_phone_number,verified_name,quality_rating,status'],
                    $errors,
                    'phone_core',
                );
                if (! $phone) {
                    $phoneError = $errors['phone_core'] ?? [];
                    throw new MetaApiException(
                        'Meta could not retrieve the configured phone number. Check the token, permissions, and Phone Number ID.',
                        (int) ($phoneError['http_status'] ?? 502),
                        false,
                        isset($phoneError['code']) ? (int) $phoneError['code'] : null,
                    );
                }
                unset($errors['phone']);

                foreach (['name_status', 'code_verification_status'] as $documentedOptionalField) {
                    $optional = $this->requestAccountInformation(
                        $config,
                        $accessToken,
                        $config->phone_number_id,
                        ['fields' => $documentedOptionalField],
                        $errors,
                        'phone_'.$documentedOptionalField,
                    );
                    if ($optional && array_key_exists($documentedOptionalField, $optional)) {
                        $phone[$documentedOptionalField] = $optional[$documentedOptionalField];
                    }
                }
            }

            if ($phone && (string) data_get($phone, 'id') !== (string) $config->phone_number_id) {
                throw new MetaApiException('Meta returned a different phone number ID than the configured account.', 502);
            }

            $phone ??= [];
            foreach (['platform_type', 'account_mode', 'throughput', 'is_official_business_account'] as $optionalField) {
                $optional = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $config->phone_number_id,
                    ['fields' => $optionalField],
                    $errors,
                    'phone_'.$optionalField,
                );
                if ($optional && array_key_exists($optionalField, $optional)) {
                    $phone[$optionalField] = $optional[$optionalField];
                }
            }

            $profileResponse = $this->requestAccountInformation(
                $config,
                $accessToken,
                $config->phone_number_id.'/whatsapp_business_profile',
                ['fields' => 'about,address,description,email,profile_picture_url,websites,vertical'],
                $errors,
                'profile',
            );
            $profile = data_get($profileResponse, 'data.0');
            if (! is_array($profile) && is_array($profileResponse) && ! array_key_exists('data', $profileResponse)) {
                $profile = $profileResponse;
            }

            $wabaId = $config->waba_id;
            $businessId = config('services.whatsapp.business_id') ?: null;
            $businessName = null;
            $business = null;
            $waba = null;
            $phoneNumbers = [];

            [$discoveredBusinessId, $discoveredBusinessName, $discoveredWabaId] = $this->discoverAccountOwnership(
                $config,
                $accessToken,
                $wabaId,
                $businessId,
                $errors,
            );
            $businessId = $businessId ?: $discoveredBusinessId;
            $businessName = $discoveredBusinessName;
            $wabaId = $wabaId ?: $discoveredWabaId;

            if ($wabaId) {
                $waba = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $wabaId,
                    ['fields' => 'id,name,timezone_id,message_template_namespace,account_review_status,business_verification_status,country,ownership_type,primary_business_location'],
                    $errors,
                    'waba',
                );
                $wabaStatus = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $wabaId,
                    ['fields' => 'status'],
                    $errors,
                    'waba_status',
                );
                if ($waba && array_key_exists('status', $wabaStatus ?? [])) {
                    $waba['status'] = $wabaStatus['status'];
                }

                $phoneNumbers = $this->requestAccountInformationCollection(
                    $config,
                    $accessToken,
                    $wabaId.'/phone_numbers',
                    'id,display_phone_number,verified_name,quality_rating',
                    $errors,
                    'waba_phone_numbers',
                );

                if ($phoneNumbers && ! collect($phoneNumbers)->contains(
                    fn ($item) => (string) data_get($item, 'id') === (string) $config->phone_number_id
                )) {
                    $errors['waba_phone_numbers'] = ['message' => 'The configured phone number is not listed under this WhatsApp Business Account.'];
                }
            }

            if ($businessId) {
                $business = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $businessId,
                    ['fields' => 'id,name,verification_status'],
                    $errors,
                    'business',
                );
                $businessName = data_get($business, 'name') ?: $businessName;
            }

            $permissionCheck = $this->fetchAccountPermissions($config, $accessToken, $errors);
            $tier = data_get($phone, 'whatsapp_business_manager_messaging_limit');
            if ($tier === null) {
                $limitResponse = $this->requestAccountInformation(
                    $config,
                    $accessToken,
                    $config->phone_number_id,
                    ['fields' => 'whatsapp_business_manager_messaging_limit'],
                    $errors,
                    'messaging_limit',
                );
                $tier = data_get($limitResponse, 'whatsapp_business_manager_messaging_limit');
            }

            $limit = $this->messagingLimitValue($tier);
            $syncedAt = now()->toIso8601String();

            if (! $phone && ! $profile && ! $waba && ! $business) {
                throw new MetaApiException('Meta account information could not be retrieved. Check the configured account IDs, access token, and granted permissions.', 502);
            }

            return [
                'configured' => true,
                'phone_number_id' => data_get($phone, 'id') ?: $config->phone_number_id,
                'phone' => $phone,
                'profile' => $profile,
                'waba' => $waba,
                'business' => $business,
                'business_name' => $businessName,
                'business_id' => data_get($business, 'id') ?: $businessId,
                'waba_id' => data_get($waba, 'id') ?: $wabaId,
                'app_id' => config('services.whatsapp.app_id'),
                'registered_phone_numbers' => array_values($phoneNumbers),
                'messaging_limit' => [
                    'tier' => is_string($tier) ? $tier : null,
                    'value' => $limit,
                    'used' => null,
                    'remaining' => null,
                    'usage_percent' => null,
                    'rolling_window_hours' => 24,
                    'shared_across_business_portfolio' => true,
                ],
                'permissions' => $permissionCheck,
                'errors' => $errors,
                'last_successful_sync' => $syncedAt,
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function fetchAccountPermissions(WhatsappConfig $config, string $accessToken, array &$errors): array
    {
        try {
            $appId = trim((string) config('services.whatsapp.app_id'));
            $appSecret = (string) config('services.whatsapp.app_secret');
            if ($appId === '' || $appSecret === '') {
                return [
                    'available' => false,
                    'granted' => [],
                    'metadata_access' => null,
                    'messaging_access' => null,
                    'portfolio_access' => null,
                ];
            }

            $response = $this->requestAccountInformation(
                $config,
                $appId.'|'.$appSecret,
                'debug_token',
                ['input_token' => $accessToken],
                $errors,
                'permissions',
            );
            $permissionError = $errors['permissions'] ?? [];
            $permissionMessage = strtolower((string) ($permissionError['message'] ?? ''));
            if (($permissionError['code'] ?? null) === 100
                && str_contains($permissionMessage, 'app_id')
                && str_contains($permissionMessage, 'viewing app')
                && str_contains($permissionMessage, 'did not match')) {
                $errors['app_id_mismatch'] = [
                    'message' => 'Meta rejected token validation because the configured App ID and App Secret belong to a different app than the WhatsApp access token. Set META_APP_ID and META_APP_SECRET to the pair for the app that issued this token, or issue a replacement token from the configured app.',
                    'code' => 100,
                    'trace_id' => $permissionError['trace_id'] ?? null,
                ];

                return [
                    'available' => false,
                    'token_app_id' => null,
                    'app_id_matches' => false,
                    'granted' => [],
                    'metadata_access' => null,
                    'messaging_access' => null,
                    'portfolio_access' => null,
                ];
            }

            $tokenData = data_get($response, 'data');
            $scopes = is_array(data_get($tokenData, 'scopes')) ? data_get($tokenData, 'scopes') : [];
            $grantedScopes = array_values(array_filter($scopes, 'is_string'));
            $tokenAppId = is_scalar(data_get($tokenData, 'app_id'))
                ? (string) data_get($tokenData, 'app_id')
                : null;
            $appIdMatches = $tokenAppId !== null && $tokenAppId !== ''
                ? hash_equals($appId, $tokenAppId)
                : null;

            if ($appIdMatches === false) {
                $errors['app_id_mismatch'] = [
                    'message' => 'The configured Meta App ID does not match the app that issued this WhatsApp access token. Use the matching META_APP_ID and META_APP_SECRET pair, or generate a token from the configured app.',
                    'code' => null,
                ];
            } else {
                unset($errors['app_id_mismatch']);
            }

            return [
                'available' => $response !== null && data_get($tokenData, 'is_valid') === true,
                'token_app_id' => $tokenAppId,
                'app_id_matches' => $appIdMatches,
                'granted' => $grantedScopes,
                'metadata_access' => in_array('whatsapp_business_management', $grantedScopes, true),
                'messaging_access' => in_array('whatsapp_business_messaging', $grantedScopes, true),
                'portfolio_access' => in_array('business_management', $grantedScopes, true),
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function discoverAccountOwnership(
        WhatsappConfig $config,
        string $accessToken,
        ?string $configuredWabaId,
        ?string $configuredBusinessId,
        array &$errors,
    ): array {
        try {
            $businesses = $configuredBusinessId
                ? [['id' => $configuredBusinessId]]
                : $this->requestAccountInformationCollection(
                    $config,
                    $accessToken,
                    'me/businesses',
                    'id,name',
                    $errors,
                    'business_discovery',
                    ['limit' => 50],
                );

            foreach (array_slice($businesses, 0, 25) as $candidateBusiness) {
                $candidateBusinessId = data_get($candidateBusiness, 'id');
                if (! is_string($candidateBusinessId) || $candidateBusinessId === '') {
                    continue;
                }

                foreach (['owned_whatsapp_business_accounts', 'client_whatsapp_business_accounts'] as $edge) {
                    $accounts = $this->requestAccountInformationCollection(
                        $config,
                        $accessToken,
                        $candidateBusinessId.'/'.$edge,
                        'id,name',
                        $errors,
                        'business_'.$edge,
                        ['limit' => 100],
                    );

                    foreach ($accounts as $candidateWaba) {
                        $candidateWabaId = data_get($candidateWaba, 'id');
                        if (! is_string($candidateWabaId) || $candidateWabaId === '') {
                            continue;
                        }

                        if ($configuredWabaId && $candidateWabaId !== (string) $configuredWabaId) {
                            continue;
                        }

                        if (! $configuredWabaId) {
                            $numbers = $this->requestAccountInformationCollection(
                                $config,
                                $accessToken,
                                $candidateWabaId.'/phone_numbers',
                                'id',
                                $errors,
                                'business_phone_number_match',
                                ['limit' => 100],
                            );

                            if (! collect($numbers)->contains(
                                fn ($item) => (string) data_get($item, 'id') === (string) $config->phone_number_id
                            )) {
                                continue;
                            }
                        }

                        return [
                            $candidateBusinessId,
                            data_get($candidateBusiness, 'name'),
                            $candidateWabaId,
                        ];
                    }
                }

                if (isset($errors['business_owned_whatsapp_business_accounts'])
                    && isset($errors['business_client_whatsapp_business_accounts'])) {
                    break;
                }
            }

            return [null, null, null];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function requestAccountInformationCollection(
        WhatsappConfig $config,
        string $accessToken,
        string $resource,
        string $fields,
        array &$errors,
        string $section,
        array $parameters = [],
    ): array {
        try {
            $items = [];
            $after = null;

            for ($page = 0; $page < 10; $page++) {
                $query = array_merge($parameters, ['fields' => $fields, 'limit' => $parameters['limit'] ?? 100]);
                if ($after) {
                    $query['after'] = $after;
                }

                $response = $this->requestAccountInformation($config, $accessToken, $resource, $query, $errors, $section);
                if (! $response) {
                    break;
                }

                array_push($items, ...(is_array(data_get($response, 'data')) ? data_get($response, 'data') : []));
                $next = data_get($response, 'paging.next') ? data_get($response, 'paging.cursors.after') : null;
                if (! is_string($next) || $next === '' || $next === $after) {
                    break;
                }
                $after = $next;
            }

            return $items;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function requestAccountInformation(
        WhatsappConfig $config,
        string $accessToken,
        string $resource,
        array $parameters,
        array &$errors,
        string $section,
    ): ?array {
        try {
            try {
                $response = Http::withToken($accessToken)
                    ->connectTimeout(5)
                    ->timeout(12)
                    ->retry(2, 250, function ($exception) {
                        if ($exception instanceof ConnectionException) {
                            return true;
                        }

                        $status = $exception instanceof RequestException
                            ? $exception->response->status()
                            : null;

                        return $status === 429 || ($status !== null && $status >= 500);
                    }, false)
                    ->get($this->url($resource), $parameters);
            } catch (ConnectionException $caughtException) {
                $error = ['message' => 'Could not reach the Meta Graph API.'];
                $errors[$section] = $error;
                $this->logAccountInformationError($config, $resource, null, $error);

                return null;
            }

            if (! $response->successful()) {
                $error = [
                    'message' => $this->sanitizeAccountInformationMessage(
                        (string) ($response->json('error.message') ?: 'Meta request failed (HTTP '.$response->status().').'),
                        $accessToken,
                    ),
                    'http_status' => $response->status(),
                    'code' => is_numeric($response->json('error.code')) ? (int) $response->json('error.code') : null,
                    'subcode' => is_numeric($response->json('error.error_subcode')) ? (int) $response->json('error.error_subcode') : null,
                    'trace_id' => $response->json('error.fbtrace_id'),
                ];
                $errors[$section] = $error;
                $this->logAccountInformationError($config, $resource, $response, $error);

                return null;
            }

            $data = $response->json();
            if (! is_array($data)) {
                $error = ['message' => 'Meta returned an invalid account-information response.'];
                $errors[$section] = $error;
                $this->logAccountInformationError($config, $resource, $response, $error);

                return null;
            }

            unset($errors[$section]);

            return $data;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function logAccountInformationError(
        WhatsappConfig $config,
        string $resource,
        ?Response $response,
        array $error,
    ): void {
        try {
            Log::warning('meta.whatsapp_account_information.request_failed', [
                'config_id' => $config->getKey(),
                'endpoint' => preg_replace('/[^a-zA-Z0-9_\/-]/', '', $resource),
                'http_status' => $response?->status(),
                'meta_code' => $error['code'] ?? null,
                'meta_subcode' => $error['subcode'] ?? null,
                'message' => $error['message'] ?? 'Meta request failed.',
                'fbtrace_id' => $error['trace_id'] ?? null,
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function sanitizeAccountInformationMessage(string $message, string $accessToken): string
    {
        try {
            $appSecret = str_contains($accessToken, '|') ? substr($accessToken, strpos($accessToken, '|') + 1) : '';
            if ($accessToken !== '') {
                $message = str_replace($accessToken, '[redacted]', $message);
            }
            if ($appSecret !== '') {
                $message = str_replace($appSecret, '[redacted]', $message);
            }

            return $message;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function messagingLimitValue(mixed $tier): int|string|null
    {
        try {
            return match (strtoupper((string) $tier)) {
                'TIER_50' => 50,
                'TIER_250' => 250,
                'TIER_2K' => 2000,
                'TIER_10K' => 10000,
                'TIER_100K' => 100000,
                'TIER_UNLIMITED' => 'Unlimited',
                default => null,
            };
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function verifyPhoneNumber(WhatsappConfig $config): ?string
    {
        try {
            if (! $config->access_token || ! $config->phone_number_id) {
                return 'WhatsApp credentials are incomplete';
            }

            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->get($this->url($config->phone_number_id), ['fields' => 'id']);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);

                return 'Could not reach the Meta Graph API';
            }

            if (! $response->successful()) {
                return $this->errorMessage($response);
            }

            if ((string) $response->json('id') !== (string) $config->phone_number_id) {
                return 'Meta returned a different phone number ID';
            }

            return null;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function getDisplayPhoneNumber(WhatsappConfig $config): ?string
    {
        try {
            try {
                $accessToken = $config->access_token;
            } catch (DecryptException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                Log::warning('whatsapp.phone_number_metadata_unavailable', ['reason' => 'token_decryption_failed']);

                return null;
            }

            if (! $accessToken || ! $config->phone_number_id) {
                return null;
            }

            try {
                $response = Http::withToken($accessToken)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->get($this->url($config->phone_number_id), [
                        'fields' => 'id,display_phone_number',
                    ]);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                Log::warning('whatsapp.phone_number_metadata_unavailable', ['reason' => 'connection']);

                return null;
            }

            if (! $response->successful()) {
                Log::warning('whatsapp.phone_number_metadata_unavailable', ['status' => $response->status()]);

                return null;
            }

            if ((string) $response->json('id') !== (string) $config->phone_number_id) {
                Log::warning('whatsapp.phone_number_metadata_unavailable', ['reason' => 'id_mismatch']);

                return null;
            }

            $number = $response->json('display_phone_number');

            return is_string($number) && trim($number) !== '' ? trim($number) : null;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function exchangeEmbeddedSignupCode(string $code): ?string
    {
        $appId = (string) config('services.whatsapp.app_id');
        $appSecret = (string) config('services.whatsapp.app_secret');

        try {
            $response = Http::withoutRedirecting()->connectTimeout(5)->timeout(12)->get($this->url('oauth/access_token'), [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'code' => $code,
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    public function embeddedSignupPhone(WhatsappConfig $config): ?array
    {
        $errors = [];
        $permissions = $this->fetchAccountPermissions($config, $config->access_token, $errors);
        if (! $permissions['available'] || ($permissions['app_id_matches'] ?? false) !== true
            || ! $permissions['metadata_access'] || ! $permissions['messaging_access']
            || $this->verifyWabaPhoneNumber($config) !== null) {
            return null;
        }

        $phone = $this->requestAccountInformation($config, $config->access_token, $config->phone_number_id, [
            'fields' => 'id,display_phone_number,verified_name,platform_type,status',
        ], $errors, 'phone');

        return is_array($phone) && (string) ($phone['id'] ?? '') === (string) $config->phone_number_id
            ? $phone : null;
    }

    public function verifyWabaPhoneNumber(WhatsappConfig $config): ?string
    {
        try {
            $after = null;

            do {
                try {
                    $response = Http::withToken($config->access_token)
                        ->connectTimeout(10)
                        ->timeout(20)
                        ->get($this->url($config->waba_id.'/phone_numbers'), array_filter([
                            'fields' => 'id',
                            'limit' => 100,
                            'after' => $after,
                        ]));
                } catch (ConnectionException $caughtException) {
                    BackendExceptionLog::write($caughtException, __METHOD__);

                    return 'Could not reach the Meta Graph API';
                }

                if (! $response->successful()) {
                    return $this->errorMessage($response);
                }

                if (collect($response->json('data', []))->contains(
                    fn ($phone) => (string) data_get($phone, 'id') === (string) $config->phone_number_id
                )) {
                    return null;
                }

                $next = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;
                if ($after === $next) {
                    break;
                }
                $after = $next;
            } while ($after);

            return 'The phone number is not listed under this WhatsApp Business Account.';
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function registerPhoneNumber(WhatsappConfig $config, string $pin): ?string
    {
        try {
            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->post($this->url($config->phone_number_id.'/register'), [
                        'messaging_product' => 'whatsapp',
                        'pin' => $pin,
                    ]);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);

                return 'Could not reach the Meta Graph API';
            }

            if ($response->successful()) {
                return null;
            }

            $error = $this->errorMessage($response);

            return preg_match('/already.*registered/i', $error) ? null : $error;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function verifyAppSubscription(WhatsappConfig $config): ?string
    {
        try {
            if (! $config->waba_id) {
                return 'No WhatsApp Business Account ID is configured.';
            }

            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->get($this->url($config->waba_id.'/subscribed_apps'));
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);

                return 'Could not reach the Meta Graph API';
            }

            if (! $response->successful()) {
                return $this->errorMessage($response);
            }

            $appIds = collect($response->json('data', []))
                ->map(fn ($app) => trim((string) data_get($app, 'whatsapp_business_api_data.id', data_get($app, 'id', ''))))
                ->filter()
                ->unique()
                ->values();

            if ($appIds->isEmpty()) {
                return 'Meta returned no apps subscribed to this WABA. Check the WABA ID, app access to the business account, and the WhatsApp webhook configuration in Meta.';
            }

            $appId = trim((string) config('services.whatsapp.app_id'));
            if ($appId === '' || $appIds->contains($appId)) {
                return null;
            }

            return sprintf(
                'This WABA is subscribed to Meta app ID(s) %s, but META_APP_ID is %s. Set META_APP_ID to the app that issued the WhatsApp access token.',
                $appIds->implode(', '),
                $appId,
            );
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function subscribeApp(WhatsappConfig $config): ?string
    {
        try {
            if (! $config->waba_id) {
                return null;
            }

            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->post($this->url($config->waba_id.'/subscribed_apps'));
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);

                return 'Could not reach the Meta Graph API';
            }

            return $response->successful() ? null : $this->errorMessage($response);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function uploadMessageMedia(WhatsappConfig $config, UploadedFile $file): string
    {
        try {
            $stream = Utils::tryFopen($file->getPathname(), 'rb');

            try {
                return $this->uploadMessageMediaStream($config, $stream, $file->getClientOriginalName(), (string) $file->getMimeType());
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function uploadMessageMediaStream(WhatsappConfig $config, mixed $stream, string $filename, string $mimeType): string
    {
        try {
            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(60)
                    ->attach(
                        'file',
                        $stream,
                        $filename,
                        ['Content-Type' => $mimeType],
                    )
                    ->post($this->url($config->phone_number_id.'/media'), [
                        'messaging_product' => 'whatsapp',
                        'type' => $mimeType,
                    ]);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not upload the attachment to Meta.', 502);
            }

            if (! $response->successful()) {
                throw $this->metaException($response);
            }

            $mediaId = $response->json('id');
            if (! is_string($mediaId) || $mediaId === '') {
                throw new MetaApiException('Meta did not return an attachment ID.', $response->status());
            }

            return $mediaId;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function messageMediaMetadata(WhatsappConfig $config, string $mediaId): array
    {
        try {
            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(5)
                    ->timeout(10)
                    ->get($this->url($mediaId), ['phone_number_id' => $config->phone_number_id]);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not check the header media with Meta.', 502);
            }

            if (! $response->successful()) {
                throw $this->metaException($response);
            }

            return $response->json() ?? [];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function uploadTemplateHeader(WhatsappConfig $config, UploadedFile $file): string
    {
        try {
            $appId = config('services.whatsapp.app_id');
            if (! $appId) {
                throw new \RuntimeException('Set META_APP_ID before uploading template header media.');
            }

            $authorization = ['Authorization' => 'OAuth '.$config->access_token];
            $query = http_build_query([
                'file_length' => $file->getSize(),
                'file_type' => $file->getMimeType(),
                'file_name' => $file->getClientOriginalName(),
            ]);

            try {
                $session = Http::withHeaders($authorization)->withoutRedirecting()
                    ->connectTimeout(10)
                    ->timeout(30)
                    ->post($this->url($appId.'/uploads').'?'.$query);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not start the Meta template media upload.', 502);
            }

            if (! $session->successful()) {
                throw $this->metaException($session);
            }

            $sessionId = $session->json('id');
            if (! is_string($sessionId) || ! preg_match('/\Aupload:[A-Za-z0-9_.+%=:\/-]+(?:\?sig=[A-Za-z0-9_.+%=\/-]+)?\z/', $sessionId)) {
                throw new MetaApiException('Meta did not return a template upload session.', $session->status());
            }

            $stream = Utils::tryFopen($file->getPathname(), 'rb');

            try {
                $upload = Http::withHeaders($authorization + ['file_offset' => '0'])->withoutRedirecting()
                    ->connectTimeout(10)
                    ->timeout(60)
                    ->withBody($stream, $file->getMimeType())
                    ->post($this->url($sessionId));
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not upload the template header to Meta.', 502);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $upload->successful()) {
                throw $this->metaException($upload);
            }

            $handle = $upload->json('h');
            if (! is_string($handle) || ! TemplateApprovalPayload::approvalHandle($handle)) {
                throw new MetaApiException('Meta did not return a template header handle.', $upload->status());
            }

            return $handle;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function downloadMessageMedia(WhatsappConfig $config, string $mediaId, string $type, ?int $maxBytes = null): array
    {
        try {
            try {
                $metadata = Http::withToken($config->access_token)
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->get($this->url($mediaId));
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not reach Meta to retrieve this attachment.', 502);
            }

            if (! $metadata->successful()) {
                throw $this->metaException($metadata);
            }

            $limit = min(WhatsappMedia::maxBytes($type), $maxBytes ?? PHP_INT_MAX);
            $reportedSize = $metadata->json('file_size');
            if (is_numeric($reportedSize) && (int) $reportedSize > $limit) {
                throw new \RuntimeException('This attachment exceeds the supported download size.');
            }

            $url = $metadata->json('url');
            $parts = is_string($url) ? parse_url($url) : false;
            $host = strtolower((string) ($parts['host'] ?? ''));
            $trustedHost = $host === 'fbsbx.com'
                || str_ends_with($host, '.fbsbx.com')
                || $host === 'fbcdn.net'
                || str_ends_with($host, '.fbcdn.net');

            if (($parts['scheme'] ?? null) !== 'https' || ! $trustedHost) {
                throw new \RuntimeException('Meta returned an invalid attachment URL.');
            }

            try {
                $download = Http::withToken($config->access_token)
                    ->withOptions(['allow_redirects' => false])
                    ->connectTimeout(10)
                    ->timeout(60)
                    ->get($url);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                throw new MetaApiException('Could not download the attachment from Meta.', 502);
            }

            if (! $download->successful()) {
                throw $this->metaException($download);
            }

            $body = $download->toPsrResponse()->getBody();
            $size = $body->getSize();
            if ($size === null || $size > $limit) {
                $body->close();
                throw new \RuntimeException('This attachment exceeds the supported download size.');
            }
            $body->rewind();

            return [
                'body' => $body,
                'mime_type' => $metadata->json('mime_type') ?: $download->header('Content-Type'),
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function sendMessage(WhatsappConfig $config, string $to, array $payload): array
    {
        try {
            $response = Http::withToken($config->access_token)->acceptJson()->withoutRedirecting()
                ->connectTimeout(10)
                ->timeout(30)
                ->post($this->url($config->phone_number_id.'/messages'), array_merge([
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                ], $payload));

            if (! $response->successful()) {
                $providerCode = $response->json('error.code');

                throw new MetaApiException(
                    $this->errorMessage($response),
                    $response->status(),
                    $response->redirect() || $response->status() >= 500,
                    is_numeric($providerCode) ? (int) $providerCode : null,
                    $this->errorDetails($response),
                );
            }

            $decoded = $response->json();
            $wamid = data_get($decoded, 'messages.0.id');
            if (! $wamid) {
                throw new MetaApiException(
                    'WhatsApp accepted the request without returning a message ID',
                    $response->status(),
                    true,
                );
            }

            return [
                'wamid' => $wamid,
                'timestamp' => data_get($decoded, 'messages.0.timestamp'),
                'response' => $decoded,
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    /**
     * Tell Meta that the business has read the customer's latest inbound message.
     *
     * This is the only way to produce the customer-side blue ticks. It must be
     * called only when an agent actually views the conversation, never on
     * webhook receipt or inbox list loads.
     */
    public function markMessageRead(WhatsappConfig $config, string $wamid): bool
    {
        try {
            if ($wamid === '' || ! $config->access_token || ! $config->phone_number_id) {
                return false;
            }

            try {
                $response = Http::withToken($config->access_token)
                    ->connectTimeout(2)
                    ->timeout(6)
                    ->post($this->url($config->phone_number_id.'/messages'), [
                        'messaging_product' => 'whatsapp',
                        'status' => 'read',
                        'message_id' => $wamid,
                    ]);
            } catch (ConnectionException $caughtException) {
                BackendExceptionLog::write($caughtException, __METHOD__);
                Log::warning('whatsapp.read_receipt.connection_failed', [
                    'config_id' => $config->getKey(),
                    'owner_id' => $config->owner_id,
                ]);

                return false;
            }

            if (! $response->successful()) {
                Log::warning('whatsapp.read_receipt.rejected', [
                    'config_id' => $config->getKey(),
                    'owner_id' => $config->owner_id,
                    'http_status' => $response->status(),
                    'meta_code' => $response->json('error.code'),
                    'fbtrace_id' => $response->json('error.fbtrace_id'),
                ]);

                return false;
            }

            return $response->json('success') !== false;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);

            return false;
        }
    }

    public function createTemplate(WhatsappConfig $config, array $payload): array
    {
        try {
            $response = Http::withToken($config->access_token)->acceptJson()->withoutRedirecting()
                ->connectTimeout(10)
                ->timeout(30)
                ->post($this->url($config->waba_id.'/message_templates'), $payload);

            if (! $response->successful()) {
                throw $this->metaException($response);
            }

            return $response->json() ?? [];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function fetchTemplates(WhatsappConfig $config): array
    {
        try {
            $templates = [];
            $after = null;
            $seen = [];
            do {
                $response = Http::withToken($config->access_token)
                    ->acceptJson()->withoutRedirecting()
                    ->connectTimeout(10)
                    ->timeout(30)
                    ->get($this->url($config->waba_id.'/message_templates'), array_filter([
                        'limit' => 100,
                        'fields' => self::TEMPLATE_FIELDS,
                        'after' => $after,
                    ]));

                if (! $response->successful()) {
                    throw $this->metaException($response);
                }

                array_push($templates, ...($response->json('data') ?? []));
                $after = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;
                if ($response->json('paging.next') && (! is_string($after) || $after === '' || isset($seen[$after]))) {
                    throw new MetaApiException('Meta returned an invalid template pagination cursor.', 502);
                }
                if ($after !== null) {
                    $seen[$after] = true;
                }
            } while ($after !== null);

            return $templates;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function fetchTemplate(WhatsappConfig $config, string $id): array
    {
        try {
            $response = Http::withToken($config->access_token)
                ->connectTimeout(3)
                ->timeout(8)
                ->get($this->url($id), ['fields' => self::TEMPLATE_FIELDS]);

            if (! $response->successful()) {
                throw $this->metaException($response);
            }

            return $response->json() ?? [];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function textPayload(string $body): array
    {
        try {
            return ['type' => 'text', 'text' => ['body' => $body]];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function buttonsPayload(string $body, array $buttons, ?string $header = null, ?string $footer = null): array
    {
        try {
            $interactive = [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => [
                    'buttons' => collect($buttons)
                        ->take(3)
                        ->map(fn (array $button) => [
                            'type' => 'reply',
                            'reply' => [
                                'id' => trim((string) ($button['id'] ?? '')),
                                'title' => mb_substr((string) ($button['title'] ?? ''), 0, 20),
                            ],
                        ])
                        ->values()
                        ->all(),
                ],
            ];

            $header = trim((string) $header);
            $footer = trim((string) $footer);
            if ($header !== '') {
                $interactive['header'] = ['type' => 'text', 'text' => mb_substr($header, 0, 60)];
            }
            if ($footer !== '') {
                $interactive['footer'] = ['text' => mb_substr($footer, 0, 60)];
            }

            return ['type' => 'interactive', 'interactive' => $interactive];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function listPayload(string $body, string $button, array $sections, ?string $header = null, ?string $footer = null): array
    {
        try {
            $interactive = [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => mb_substr($button, 0, 20),
                    'sections' => collect($sections)
                        ->take(10)
                        ->map(fn (array $section, int $index) => [
                            'title' => mb_substr(trim((string) ($section['title'] ?? '')), 0, 24) ?: (count($sections) > 1 ? 'Options '.($index + 1) : 'Options'),
                            'rows' => collect($section['rows'] ?? [])
                                ->take(10)
                                ->map(fn (array $row) => [
                                    'id' => trim((string) ($row['id'] ?? '')),
                                    'title' => mb_substr((string) ($row['title'] ?? ''), 0, 24),
                                    ...(empty($row['description']) ? [] : ['description' => mb_substr((string) $row['description'], 0, 72)]),
                                ])
                                ->values()
                                ->all(),
                        ])
                        ->values()
                        ->all(),
                ],
            ];

            $header = trim((string) $header);
            $footer = trim((string) $footer);
            if ($header !== '') {
                $interactive['header'] = ['type' => 'text', 'text' => mb_substr($header, 0, 60)];
            }
            if ($footer !== '') {
                $interactive['footer'] = ['text' => mb_substr($footer, 0, 60)];
            }

            return ['type' => 'interactive', 'interactive' => $interactive];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function messageMediaPayload(string $type, string $mediaId, ?string $caption, string $filename, ?string $mimeType = null): array
    {
        try {
            $media = ['id' => $mediaId];
            if ($type === 'document') {
                $media['filename'] = $filename;
            }
            if ($type !== 'audio' && $caption !== null && $caption !== '') {
                $media['caption'] = $caption;
            }
            if ($type === 'audio' && $mimeType && str_starts_with(strtolower($mimeType), 'audio/ogg')) {
                $media['voice'] = true;
            }

            return [
                'type' => $type,
                $type => $media,
            ];
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function templatePayload(string $name, string $language, array $variables, ?array $headerMedia = null, ?array $sendComponents = null): array
    {
        try {
            $payload = [
                'type' => 'template',
                'template' => [
                    'name' => $name,
                    'language' => ['code' => $language],
                ],
            ];

            if ($sendComponents !== null) {
                if ($sendComponents) {
                    $payload['template']['components'] = $sendComponents;
                }

                return $payload;
            }

            $components = [];
            if ($headerMedia) {
                $type = strtolower($headerMedia['type']);
                $media = ['id' => $headerMedia['id']];
                if ($type === 'document' && ! empty($headerMedia['filename'])) {
                    $media['filename'] = $headerMedia['filename'];
                }

                $components[] = [
                    'type' => 'header',
                    'parameters' => [[
                        'type' => $type,
                        $type => $media,
                    ]],
                ];
            }

            if ($variables) {
                $components[] = [
                    'type' => 'body',
                    'parameters' => array_map(
                        fn ($value) => ['type' => 'text', 'text' => (string) $value],
                        array_values($variables),
                    ),
                ];
            }

            if ($components) {
                $payload['template']['components'] = $components;
            }

            return $payload;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function url(string $resource): string
    {
        try {
            return sprintf(
                'https://%s/%s/%s',
                config('services.whatsapp.host'),
                config('services.whatsapp.api_version'),
                $resource,
            );
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function errorMessage(Response $response): string
    {
        try {
            return $response->json('error.message') ?: 'Meta request failed (HTTP '.$response->status().')';
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function errorDetails(Response $response): ?string
    {
        try {
            $details = $response->json('error.error_data.details');

            return is_string($details) && trim($details) !== '' ? trim($details) : null;
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function metaException(Response $response): MetaApiException
    {
        try {
            $providerCode = $response->json('error.code');

            return new MetaApiException(
                $this->errorMessage($response),
                $response->status(),
                $response->status() >= 500,
                is_numeric($providerCode) ? (int) $providerCode : null,
                $this->errorDetails($response),
                is_numeric($response->json('error.error_subcode')) ? (int) $response->json('error.error_subcode') : null,
                is_string($response->json('error.error_user_title')) ? $response->json('error.error_user_title') : null,
                is_string($response->json('error.error_user_msg')) ? $response->json('error.error_user_msg') : null,
                is_string($response->json('error.fbtrace_id')) ? $response->json('error.fbtrace_id') : null,
            );
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}
