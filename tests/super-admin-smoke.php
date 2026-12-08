<?php

// Ye smoke test isolated database mein Super Admin aur WhatsApp flows check karta hai.

use App\Models\ApiKey;
use App\Models\Organization;
use App\Models\QuickReply;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use Illuminate\Support\Facades\Http;
use App\Support\AccountContext;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../vendor/autoload.php';

putenv('APP_ENV=testing');
putenv('CACHE_STORE=array');
putenv('SESSION_DRIVER=array');
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null,
    'cache.default' => 'array',
    'session.driver' => 'array',
]);
DB::purge('sqlite');
if (DB::connection()->getDatabaseName() !== ':memory:' || ! $app->environment('testing')) {
    throw new RuntimeException('The smoke test requires isolated in-memory SQLite.');
}

// Check fail hone par reason print karke test rokta hai.
function check(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, $message.PHP_EOL);
        exit(1);
    }
}

check(Artisan::call('migrate', ['--force' => true]) === 0, 'Migrations failed on SQLite.');
$adminRole = Role::create(['name' => 'Super Admin', 'slug' => 'super_admin', 'is_active' => true, 'module_access' => []]);
$ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner', 'is_active' => true, 'module_access' => ['workspace']]);
$makeUser = fn ($name, $role) => User::create([
    'name' => $name, 'email' => strtolower($name).'@example.test', 'role_id' => $role->id,
    'password' => Hash::make('Smoke-Test-Only-123!'), 'is_active' => true, 'email_verified_at' => now(),
]);
$admin = $makeUser('Admin', $adminRole);
$ownerA = $makeUser('Alpha', $ownerRole);
$ownerB = $makeUser('Beta', $ownerRole);
$a = Organization::create(['name' => 'Alpha', 'owner_user_id' => $ownerA->id, 'status' => 'active']);
$b = Organization::create(['name' => 'Beta', 'owner_user_id' => $ownerB->id, 'status' => 'active']);

$kernel = $app->make(Kernel::class);
$visit = function (User $actor, string $method, string $path, array $input = []) use ($kernel) {
    Auth::guard('web')->setUser($actor);
    $request = Request::create($path, $method, $input, [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_REFERER' => url('/super-admin'),
    ]);
    if ($request->isMethod('GET')) {
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Version', app(App\Http\Middleware\HandleInertiaRequests::class)->version($request) ?? '');
    }
    return $kernel->handle($request);
};

check($visit($ownerA, 'GET', '/super-admin/operations/api-keys')->getStatusCode() === 403, 'Customer entered the admin console.');
$pathA = "/super-admin/organizations/{$a->id}/directory/quick-replies";
$pathB = "/super-admin/organizations/{$b->id}/directory/quick-replies";
check($visit($admin, 'POST', $pathB, ['title' => 'Shipping', 'body' => 'Shipping text'])->isRedirection(), 'Create failed.');
$reply = QuickReply::query()->forOwner($ownerB->id)->firstOrFail();
check($visit($admin, 'PUT', $pathA.'/'.$reply->id, ['title' => 'Wrong tenant', 'body' => 'Wrong'])->getStatusCode() === 404, 'Cross-tenant edit was allowed.');
check($visit($admin, 'PUT', $pathB.'/'.$reply->id, ['title' => 'Updated', 'body' => 'New text'])->isRedirection(), 'Update failed.');
check(QuickReply::query()->forOwner($ownerB->id)->findOrFail($reply->id)->title === 'Updated', 'Updated data missing.');
check($visit($admin, 'DELETE', $pathB.'/'.$reply->id)->isRedirection(), 'Delete failed.');
check(!QuickReply::query()->forOwner($ownerB->id)->whereKey($reply->id)->exists(), 'Deleted reply still exists.');

$key = AccountContext::runFor($ownerB->id, fn () => ApiKey::query()->create([
    'owner_id' => $ownerB->id, 'name' => 'Integration', 'key_prefix' => 'example_key_',
    'key_hash' => hash('sha256', 'fake-key'), 'is_active' => true,
]));
$keyPath = fn ($organization) => "/super-admin/organizations/{$organization->id}/operations/api-keys/{$key->id}/disable";
$rejected = $visit($admin, 'PATCH', $keyPath($a));
check($rejected->getStatusCode() === 404, 'Cross-tenant revoke returned HTTP '.$rejected->getStatusCode().'.');
$list = $visit($admin, 'GET', '/super-admin/operations/api-keys');
check($list->isSuccessful(), 'API key listing returned HTTP '.$list->getStatusCode().'.');
check(!str_contains($list->getContent(), 'key_hash') && !str_contains($list->getContent(), hash('sha256', 'fake-key')), 'Credential hash leaked.');
check($visit($admin, 'PATCH', $keyPath($b))->isRedirection(), 'Revocation request failed.');
check(DB::table('api_keys')->where('id', $key->id)->value('revoked_at') !== null, 'Revocation was not persisted.');
check($visit($admin, 'GET', "/super-admin/reports?organization_id={$b->id}&days=7")->isSuccessful(), 'Reports failed.');
check($visit($admin, 'GET', '/super-admin/system-health')->isSuccessful(), 'System health failed.');
$alpha = "/super-admin/organizations/{$a->id}";
$beta = "/super-admin/organizations/{$b->id}";
check(str_ends_with($visit($admin, 'GET', $alpha)->headers->get('Location'), $alpha.'/overview'), 'Legacy organization URL did not redirect to its overview.');
foreach (['overview', 'users', 'users/create', 'access/permissions', 'access/roles', 'whatsapp', 'directory/contacts', 'reports', 'settings'] as $section) {
    $response = $visit($admin, 'GET', $alpha.'/'.$section);
    check($response->isSuccessful(), $section.' returned HTTP '.$response->getStatusCode());
    $props = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
    check($props['organizationContext']['id'] === $a->id, $section.' rendered the wrong workspace.');
}
$agentRole = Role::firstOrCreate(['slug' => 'agent'], ['name' => 'Agent', 'is_active' => true, 'module_access' => ['inbox']]);
$createdMember = $visit($admin, 'POST', $alpha.'/users', [
    'name' => 'Member Alpha', 'email' => 'member-alpha@example.test', 'organization_id' => $b->id,
    'role_id' => $agentRole->id, 'password' => 'Smoke-Test-Member-123!', 'password_confirmation' => 'Smoke-Test-Member-123!',
]);
check($createdMember->isRedirection(), 'Organization member create did not redirect.');
check(User::where('email', 'member-alpha@example.test')->value('owner_id') === $ownerA->id, 'The form organization ID overrode member creation scope.');
check($visit($admin, 'POST', $beta.'/roles', ['name' => 'Custom role', 'permission_ids' => []])->isRedirection(), 'Create workspace role failed.');
$customRole = Role::where('owner_id', $ownerB->id)->where('name', 'Custom role')->firstOrFail();
check($visit($admin, 'PUT', $alpha.'/roles/'.$customRole->id, ['name' => 'Out of scope', 'permission_ids' => []])->getStatusCode() === 404, 'Cross-tenant role update was allowed.');
check($visit($admin, 'PUT', $beta.'/roles/'.$customRole->id, ['name' => 'Updated role', 'permission_ids' => []])->isRedirection(), 'Update workspace role failed.');
check($customRole->fresh()->name === 'Updated role', 'Role update was not persisted.');
check($visit($admin, 'DELETE', $beta.'/roles/'.$customRole->id)->isRedirection() && $customRole->fresh() === null, 'Delete unused workspace role failed.');
check($visit($admin, 'GET', $alpha."/users/{$ownerB->id}")->getStatusCode() === 404, 'Another organization member was visible.');
$scopedReports = json_decode($visit($admin, 'GET', $alpha.'/reports?organization_id='.$b->id)->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
check($scopedReports['filters']['organization_id'] === $a->id, 'A query parameter overrode scoped reports.');

foreach ([$ownerA, $ownerB] as $owner) {
    AccountContext::runFor($owner->id, fn () => WhatsappConfig::create([
        'phone_number_id' => (string) (1000 + $owner->id), 'waba_id' => '2000',
        'access_token' => 'fake-token-'.$owner->id, 'verify_token' => 'fake-verify-'.$owner->id, 'status' => 'connected',
    ]));
}
$aConfig = WhatsappConfig::query()->forOwner($ownerA->id)->firstOrFail();
$bConfig = WhatsappConfig::query()->forOwner($ownerB->id)->firstOrFail();
$whatsappPage = $visit($admin, 'GET', $alpha.'/whatsapp?organization_id='.$b->id);
$whatsappProps = json_decode($whatsappPage->getContent(), true, flags: JSON_THROW_ON_ERROR)['props'];
check($whatsappProps['workspaceAccount']['id'] === $aConfig->id && ! str_contains($whatsappPage->getContent(), 'fake-token-'), 'Wrong configuration or credentials leaked.');
Http::preventStrayRequests();
$app->instance(MetaCloudApiService::class, new class extends MetaCloudApiService {
    public function verifyPhoneNumber(WhatsappConfig $config): ?string
    {
        return null;
    }
    public function verifyWabaPhoneNumber(WhatsappConfig $config): ?string
    {
        return null;
    }
    public function verifyAppSubscription(WhatsappConfig $config): ?string
    {
        return null;
    }
    public function fetchAccountInformation(WhatsappConfig $config): array
    {
        return ['phone' => ['display_phone_number' => '+1 202 555 0100', 'verified_name' => 'Alpha Verified'], 'waba' => ['name' => 'Alpha Business']];
    }
});
config(['services.whatsapp.app_id' => '3000']);
$refresh = $visit($admin, 'POST', $alpha.'/whatsapp/refresh');
check($refresh->isSuccessful() && str_contains($refresh->getContent(), 'Alpha Verified'), 'Mocked Meta verification did not return verified display metadata.');
$subscription = $visit($admin, 'POST', $alpha.'/whatsapp/refresh', ['subscription' => true]);
check($subscription->isSuccessful() && json_decode($subscription->getContent(), true)['verification']['subscription'] === 'verified', 'Mocked subscription verification failed.');
$otherWhatsApp = $visit($admin, 'GET', $beta.'/whatsapp');
check(!str_contains($otherWhatsApp->getContent(), 'Alpha Verified'), 'Cached Meta details crossed organization boundaries.');

config(['services.whatsapp.app_secret' => 'signed-test-only']);
$body = json_encode(['entry' => [['id' => (string) $aConfig->waba_id, 'changes' => [[
    'field' => 'messages',
    'value' => [
        'metadata' => ['phone_number_id' => (string) $aConfig->phone_number_id],
        'statuses' => [['id' => 'wamid.smoke_status', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp]],
    ],
]]]]], JSON_THROW_ON_ERROR);
$webhook = Request::create('/api/whatsapp/webhook', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'signed-test-only'),
], $body);
$webhookResult = $kernel->handle($webhook);
$kernel->terminate($webhook, $webhookResult);
check($webhookResult->isSuccessful(), 'Signed test webhook failed.');
check(DB::table('whatsapp_webhook_events')->where('owner_id', $ownerA->id)->where('message_id', 'wamid.smoke_status')->where('status', 'processed')->exists(), 'Webhook metadata was not stored for the mapped organization.');
check(! str_contains($visit($admin, 'GET', $beta.'/operations/webhook-events')->getContent(), 'wamid.smoke_status'), 'Webhook event was visible in the wrong workspace.');
$invalidWebhook = Request::create('/api/whatsapp/webhook', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
], $body);
$invalidResult = $kernel->handle($invalidWebhook);
$kernel->terminate($invalidWebhook, $invalidResult);
check($invalidResult->getStatusCode() === 403 && DB::table('whatsapp_webhook_events')->count() === 1, 'Invalid signatures must not record events.');

DB::table('enquiry_api_logs')->insert([
    'api_key_id' => $key->id, 'application_name' => 'QA Integration', 'enquiry_id' => 'BETA-HISTORICAL',
    'enquiry_type' => 'smoke', 'phone' => '12025550123', 'status' => 'sent',
    'owner_id' => $ownerB->id, 'created_at' => now()->subDays(160),
]);
$betaApi = $visit($admin, 'GET', $beta.'/operations/api-requests');
$alphaApi = $visit($admin, 'GET', $alpha.'/operations/api-requests');
check($betaApi->isSuccessful() && str_contains($betaApi->getContent(), 'BETA-HISTORICAL'), 'API reports hid older records.');
check($alphaApi->isSuccessful() && !str_contains($alphaApi->getContent(), 'BETA-HISTORICAL'), 'API reports exposed historical records from the other organization.');
$wrongVerification = $visit($admin, 'POST', $alpha."/whatsapp/{$bConfig->id}/verify");
check($wrongVerification->getStatusCode() === 404, 'Cross-tenant Meta verification returned HTTP '.$wrongVerification->getStatusCode().'.');
$duplicate = $visit($admin, 'POST', $alpha.'/whatsapp', ['phone_number_id' => $bConfig->phone_number_id, 'waba_id' => '2000']);
check($duplicate->getStatusCode() === 409, 'Duplicate WhatsApp number check returned HTTP '.$duplicate->getStatusCode().'.');
$disconnect = $visit($admin, 'DELETE', $alpha.'/whatsapp');
check($disconnect->isSuccessful(), 'Local disconnect failed with HTTP '.$disconnect->getStatusCode().'.');
check(! WhatsappConfig::query()->forOwner($ownerA->id)->exists() && WhatsappConfig::query()->forOwner($ownerB->id)->exists(), 'Disconnect affected the wrong tenant.');
$dashboardResponse = $visit($admin, 'GET', '/super-admin/dashboard-data?days=14');
check($dashboardResponse->isSuccessful(), 'Dashboard aggregation failed.');
$trend = json_decode($dashboardResponse->getContent(), true, flags: JSON_THROW_ON_ERROR)['dashboard']['trend'];
check(count($trend) === 14 && isset($trend[0]['sent'], $trend[0]['received']), 'Dashboard did not return the requested sent/received series.');
$organizationPath = "/super-admin/organizations/{$b->id}";
check($visit($admin, 'PUT', $organizationPath, ['name' => 'Beta', 'status' => 'suspended'])->isRedirection(), 'Suspension failed.');
check(! $ownerB->fresh()->is_active, 'Suspension did not disable workspace owner access.');
check($visit($admin, 'PUT', $organizationPath, ['name' => 'Beta', 'status' => 'active'])->isRedirection(), 'Reactivation failed.');
check($ownerB->fresh()->is_active, 'Reactivation did not enable workspace owner access.');
check($visit($admin, 'PUT', $organizationPath, ['status' => 'archived'])->isRedirection(), 'Archive failed.');
check($b->fresh()->status === 'archived' && ! $ownerB->fresh()->is_active, 'Archive did not preserve the organization and disable access.');
check($visit($admin, 'PUT', "/super-admin/users/{$admin->id}", ['role_id' => $ownerRole->id, 'is_active' => false])->getStatusCode() === 403, 'Platform admin could be disabled through the workspace member form.');

$legacyOwners = array_map(fn (int $number) => [
    'name' => "Legacy owner {$number}",
    'email' => "legacy-{$number}@example.test",
    'role_id' => $ownerRole->id,
    'password' => $ownerA->getAuthPassword(),
], range(1, 201));
foreach (array_chunk($legacyOwners, 100) as $batch) {
    DB::table('users')->insert($batch);
}
$registry = app(\App\Services\SuperAdmin\OrganizationService::class);
$registry->syncRegistry();
$registry->syncRegistry();
check(Organization::query()->where('name', 'like', 'Legacy owner %')->count() === 201, 'Registry failed to import all pages of legacy owners exactly once.');

echo "Super Admin authorization, tenant isolation, CRUD, credential masking, Meta diagnostics, signed webhooks, historical reports, health and registry batching passed.\n";
