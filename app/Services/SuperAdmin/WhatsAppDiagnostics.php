<?php

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WhatsAppDiagnostics
{
    public function __construct(private readonly MetaCloudApiService $meta) {}

    public function configuration(Organization $organization): ?WhatsappConfig
    {
        return WhatsappConfig::query()->forOwner($organization->owner_user_id)->latest('id')->first();
    }

    public function snapshot(Organization $organization, ?WhatsappConfig $config): array
    {
        $verification = $config ? Cache::get($this->key($config)) : null;
        if ($config && empty($verification['metadata_at'])) {
            $cached = Cache::get($config->accountInformationCacheKey());
            if ((string) data_get($cached, 'phone.id') === (string) $config->phone_number_id) {
                $verification = ($verification ?? []) + [
                    'phone' => data_get($cached, 'phone.display_phone_number'),
                    'verified_name' => data_get($cached, 'phone.verified_name'),
                    'business_name' => data_get($cached, 'waba.name') ?: data_get($cached, 'business_name'),
                    'metadata_at' => data_get($cached, 'last_successful_sync'),
                ];
            }
        }
        $events = DB::table('whatsapp_webhook_events')->where('owner_id', $organization->owner_user_id)
            ->where('created_at', '>=', now()->subDays(30));
        if ($config) {
            $events->where('connection_id', $config->id);
        }
        $counts = (clone $events)->selectRaw("COUNT(*) AS received, SUM(CASE WHEN status = 'processed' THEN 1 ELSE 0 END) AS processed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, MAX(created_at) AS last_received, MAX(processed_at) AS last_processed")->first();

        return [
            'configured' => $config !== null,
            'waba_id' => $config?->waba_id,
            'phone_number_id' => $config?->phone_number_id,
            'status' => $config?->status,
            'has_access_token' => filled($config?->getRawOriginal('access_token')),
            'has_verify_token' => filled($config?->getRawOriginal('verify_token')) || filled(config('services.whatsapp.verify_token')),
            'registration_error' => filled($config?->last_registration_error),
            'app_id' => config('services.whatsapp.app_id'),
            'graph_version' => config('services.whatsapp.api_version'),
            'callback_url' => route('whatsapp.webhook.verify'),
            'verification' => $verification,
            'events' => [
                'received' => (int) $counts->received, 'processed' => (int) $counts->processed,
                'failed' => (int) $counts->failed, 'last_received' => $counts->last_received, 'last_processed' => $counts->last_processed,
            ],
        ];
    }

    public function refresh(WhatsappConfig $config, bool $subscriptionOnly = false): array
    {
        $key = $this->key($config);
        $cached = Cache::get($key, []);
        $checkedAt = now()->toIso8601String();

        if (! $subscriptionOnly) {
            $cached['checked_at'] = $checkedAt;
            $cached['connection'] = 'failed';
            $cached['error'] = null;
            try {
                if ($this->meta->verifyPhoneNumber($config) || $this->meta->verifyWabaPhoneNumber($config)) {
                    $cached['error'] = 'Meta rejected the phone or WABA credentials. Check the token, account IDs and permissions.';
                } else {
                    $cached['connection'] = 'verified';
                    $cached['last_verified'] = $checkedAt;
                    $data = $this->meta->fetchAccountInformation($config);
                    $cached['phone'] = data_get($data, 'phone.display_phone_number');
                    $cached['verified_name'] = data_get($data, 'phone.verified_name');
                    $cached['business_name'] = data_get($data, 'waba.name') ?: data_get($data, 'business_name');
                    $cached['metadata_at'] = $checkedAt;
                }
            } catch (\Throwable) {
                $cached['error'] = 'Meta account details could not be refreshed. Check permissions and connectivity.';
            }
        } else {
            $cached['subscription_checked_at'] = $checkedAt;
            $cached['subscription'] = 'unavailable';
            if (filled(config('services.whatsapp.app_id'))) {
                try {
                    $cached['subscription'] = $this->meta->verifyAppSubscription($config) === null ? 'verified' : 'unverified';
                } catch (\Throwable) {
                    $cached['subscription'] = 'unverified';
                }
            }
        }

        Cache::put($key, $cached, now()->addDays(7));

        return $cached;
    }

    private function key(WhatsappConfig $config): string
    {
        return 'super_admin.whatsapp.'.hash('sha256', implode('|', [
            $config->owner_id, $config->id, $config->waba_id, $config->phone_number_id,
            $config->getRawOriginal('access_token'), config('services.whatsapp.app_id'), config('services.whatsapp.api_version'),
        ]));
    }
}
