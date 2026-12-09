<?php

namespace App\Services;

use App\Models\ApiKey;
use App\Models\EnquiryTemplateMapping;
use App\Models\Organization;
use App\Models\User;
use App\Support\AccountContext;
use App\Support\AdminEnquiryApplication;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Throwable;

class AdminEnquiryForm
{
    public function settings(int $owner): array
    {
        $raw = DB::table('platform_settings')->where('key', $this->settingsKey($owner))->value('value');

        return (is_string($raw) ? json_decode($raw, true) : null) ?? [];
    }

    public function save(int $owner, bool $enabled, ?int $key): array
    {
        return DB::transaction(function () use ($owner, $enabled, $key): array {
            $name = $this->settingsKey($owner);
            DB::table('platform_settings')->insertOrIgnore([
                'key' => $name, 'value' => json_encode(['t' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR),
            ]);
            $row = DB::table('platform_settings')->where('key', $name)->lockForUpdate()->first();
            $settings = json_decode($row->value, true, flags: JSON_THROW_ON_ERROR);
            $settings['enabled'] = $enabled;
            $settings['key'] = $key ?? $settings['key'] ?? null;
            DB::table('platform_settings')->where('key', $name)->update(['value' => json_encode($settings, JSON_THROW_ON_ERROR)]);

            return $settings;
        });
    }

    public function publicSettings(int $owner, string $token): array
    {
        $settings = $this->settings($owner);
        abort_unless(! empty($settings['enabled']) && isset($settings['t'], $settings['key'])
            && hash_equals($settings['t'], $token), 404);
        $user = User::find($owner);
        abort_unless($user?->is_active && $user->isOwner() && ! $user->requiresSignupVerification()
            && $user->hasModuleAccess('settings')
            && Organization::where('owner_user_id', $owner)->where('status', Organization::STATUS_ACTIVE)->exists()
            && $this->usableKey(ApiKey::forOwner($owner)->find($settings['key'])), 404);

        return $settings;
    }

    public function usableKey(?ApiKey $key): bool
    {
        return $key && $key->isUsable() && in_array('enquiries:send', $key->scopes ?? [], true);
    }

    public function mappings(int $owner, int $key, ?string $type = null)
    {
        return AccountContext::runFor($owner, function () use ($key, $type) {
            return EnquiryTemplateMapping::where('api_key_id', $key)->where('is_active', true)
                ->when($type !== null, fn ($query) => $query->where('enquiry_type', $type))
                ->with(['template', 'sender:id,owner_id,status,phone_number_id'])->get()
                ->filter(function (EnquiryTemplateMapping $mapping): bool {
                    $mapping->loadEffectiveTemplate();

                    return filled($mapping->sender?->phone_number_id) && $mapping->missingRequirements() === []
                        && (! $mapping->template_language || $mapping->template->language === $mapping->template_language);
                })->keyBy('enquiry_type');
        });
    }

    // Use the existing router and API key middleware without exposing a bearer token.
    public function forward(Request $outer, int $owner, int $key, string $method, array $payload): array
    {
        $path = $method === 'GET' ? '/api/v1/enquiry-types' : '/api/v1/enquiries';
        $inner = Request::create($path, $method, $payload, [], [], [
            'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $outer->ip(),
        ]);
        $inner->attributes->set(AdminEnquiryApplication::class, new AdminEnquiryApplication($owner, $key));
        app()->instance('request', $inner);
        try {
            $response = (clone app(Router::class))->dispatch($inner);

            return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? [],
                $response->headers->get('Retry-After')];
        } catch (Throwable $error) {
            app(ExceptionHandler::class)->report($error);

            return [503, ['error' => ['code' => 'pending', 'message' => 'The send could not be confirmed.']], null];
        } finally {
            app()->instance('request', $outer);
            app()->instance(Route::class, $outer->route());
        }
    }

    private function settingsKey(int $owner): string
    {
        return 'admin-enquiry:'.$owner;
    }
}
