<?php

use App\Http\Middleware\AuthenticateApiKey;
use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\EnquiryApiLog;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\ApiMessageTracking;
use App\Services\MetaCloudApiService;
use App\Services\OutboundWebhookTarget;
use App\Support\AccountContext;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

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
    'cache.limiter' => 'array',
    'app.debug' => false,
    'session.driver' => 'array',
    'broadcasting.default' => 'null',
    'services.api_key.rate_limit_per_minute' => 120,
]);
DB::purge('sqlite');
if (DB::connection()->getDatabaseName() !== ':memory:') {
    throw new RuntimeException('Integration smoke tests require in-memory SQLite.');
}
Artisan::call('migrate', ['--force' => true]);
Http::preventStrayRequests();

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$role = Role::create(['name' => 'Owner', 'slug' => 'owner', 'is_active' => true, 'module_access' => ['settings']]);
$makeWorkspace = function (string $name, string $phoneId) use ($role): array {
    $owner = User::create([
        'name' => $name, 'email' => strtolower($name).'@example.test', 'role_id' => $role->id,
        'password' => 'integration-smoke-only', 'is_active' => true, 'email_verified_at' => now(),
    ]);
    Organization::create(['name' => $name, 'owner_user_id' => $owner->id, 'status' => 'active']);
    AccountContext::setOwnerId($owner->id);
    $token = 'wacrm_live_'.bin2hex(random_bytes(32));
    $key = ApiKey::create([
        'created_by' => $owner->id, 'name' => $name.' API', 'key_prefix' => substr($token, 0, 23),
        'key_hash' => hash('sha256', $token), 'scopes' => ['enquiries:send', 'templates:read', 'template-mappings:read', 'messages:read'],
        'is_active' => true,
    ]);
    $template = MessageTemplate::create([
        'name' => strtolower($name).'_admission', 'language' => 'en_US', 'status' => 'APPROVED',
        'category' => 'UTILITY', 'header_type' => 'TEXT', 'header_content' => 'Hello {{1}}',
        'body_text' => 'Attention {{student_name}}',
        'buttons' => [['type' => 'URL', 'text' => 'View', 'url' => 'https://example.test/a/{{1}}']],
    ]);
    $sender = WhatsappConfig::create([
        'phone_number_id' => $phoneId, 'waba_id' => '123', 'access_token' => 'fixture-only',
        'verify_token' => 'fixture-only', 'status' => 'connected',
    ]);
    $mapping = $key->mappings()->create([
        'message_template_id' => $template->id, 'enquiry_type' => 'admission',
        'whatsapp_config_id' => $sender->id, 'template_name' => $template->name, 'template_language' => 'en_US',
        'variable_map' => ['header.1' => 'name', 'body.student_name' => 'variables.student_name', 'button.0' => 'variables.link'],
        'is_active' => true,
    ]);

    return [$owner, $key, $token, $template, $sender, $mapping];
};

[$a, $keyA, $tokenA, $templateA, $senderA, $mappingA] = $makeWorkspace('Alpha', '100001');
[$b, $keyB, $tokenB, $templateB] = $makeWorkspace('Beta', '100002');
$meta = new class extends MetaCloudApiService
{
    public array $sends = [];

    public array $uploads = [];

    public function uploadMessageMedia(WhatsappConfig $config, Illuminate\Http\UploadedFile $file): string
    {
        $this->uploads[] = [$file->getClientOriginalName(), $file->getMimeType(), $file->getSize()];

        return '100010';
    }

    public function sendMessage(WhatsappConfig $config, string $to, array $payload): array
    {
        $this->sends[] = [$config->id, $to, $payload];

        $wamid = count($this->sends) === 1 ? 'wamid.integration-smoke' : 'wamid.integration-smoke-'.count($this->sends);

        return ['wamid' => $wamid, 'response' => ['messages' => [['message_status' => 'accepted']]]];
    }
};
$app->instance(MetaCloudApiService::class, $meta);
$app->instance(OutboundWebhookTarget::class, new class extends OutboundWebhookTarget
{
    public function resolve(string $url): ?array
    {
        return parse_url($url, PHP_URL_HOST) === 'webhook.example.test' ? [] : null;
    }
});
$realQueue = Queue::getFacadeRoot();
Queue::fake();
$kernel = $app->make(Kernel::class);

// Actual session routes aur bearer routes dono framework kernel se chalata hai.
$visit = function (?User $actor, string $method, string $path, array $payload = [], array $headers = []) use ($kernel) {
    Auth::forgetGuards();
    if ($actor) {
        Auth::guard('web')->setUser($actor);
    }
    $request = Request::create($path, $method, $payload, [], [], ['HTTP_ACCEPT' => 'application/json'] + $headers);

    return $kernel->handle($request);
};
$run = fn (User $actor, ApiKey $key, string $token, string $endpoint, array $payload = [], bool $confirm = true) => $visit(
    $actor, 'POST', "/api/app/api-keys/{$key->id}/test",
    ['endpoint' => $endpoint, 'payload' => $payload, 'confirm_send' => $confirm],
    ['HTTP_X_INTEGRATION_KEY' => $token],
);
$json = fn ($response) => json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

$guide = $visit($a, 'GET', '/settings/api-integration?key='.$keyA->id, [], [
    'HTTP_X_INERTIA' => 'true',
    'HTTP_X_INERTIA_VERSION' => app(App\Http\Middleware\HandleInertiaRequests::class)->version(Request::create('/settings/api-integration')) ?? '',
]);
check($guide->getStatusCode() === 200 && $json($guide)['component'] === 'ApiIntegrationPage', 'The dedicated guide page did not load for the workspace owner.');
check($visit(null, 'GET', '/settings/api-integration')->getStatusCode() === 401, 'A guest can open the integration guide.');

$verify = $run($a, $keyA, $tokenA, 'me');
check($verify->getStatusCode() === 200, 'Bearer verification failed: '.$verify->getContent());
check($json($verify)['data']['key']['id'] === $keyA->id && $verify->headers->has('X-Execution-Time-Ms'), 'Application or timing response is wrong.');
check($run($a, $keyB, $tokenB, 'me')->getStatusCode() === 404, 'Cross-workspace key binding was allowed.');
check($run($a, $keyA, $tokenB, 'me')->getStatusCode() === 401, 'A different application key was accepted.');
check($run($a, $keyA, $tokenA, 'invalid')->getStatusCode() === 422, 'Unlisted endpoint was allowed.');

$templates = $json($run($a, $keyA, $tokenA, 'templates'))['data'];
check(array_column($templates, 'id') === [$templateA->id], 'Templates leaked across workspaces.');
check(array_column($templates[0]['required_variables'], 'key') === ['body.student_name', 'header.1', 'button.0'], 'Template variable discovery is incorrect.');
AccountContext::setOwnerId($a->id);
for ($index = 1; $index <= 26; $index++) {
    MessageTemplate::create([
        'name' => 'example_'.$index, 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY',
        'body_text' => 'Example template',
    ]);
}
MessageTemplate::create([
    'name' => 'unapproved', 'language' => 'en_US', 'status' => 'PENDING', 'category' => 'UTILITY', 'body_text' => 'Pending template',
]);
$allTemplates = $json($run($a, $keyA, $tokenA, 'templates'));
check(count($allTemplates['data']) === 27 && $allTemplates['meta']['total'] === 27, 'Templates were paginated or included unapproved or foreign records.');
$mappings = $json($run($a, $keyA, $tokenA, 'mappings'))['data'];
check(array_column($mappings, 'template_name') === [$templateA->name], 'Mappings leaked across workspaces.');
$types = $json($run($a, $keyA, $tokenA, 'types', ['include' => 'fields']));
check($types['fields']['admission'] === ['variables.student_name', 'name', 'variables.link'], 'Mapped API fields are incorrect.');

AccountContext::setOwnerId($a->id);
$keyA->update(['scopes' => []]);
check($run($a, $keyA, $tokenA, 'templates')->getStatusCode() === 403, 'Missing scope was accepted.');
AccountContext::setOwnerId($a->id);
$keyA->update(['scopes' => ApiKey::SCOPES, 'is_active' => false]);
$disabledKey = $run($a, $keyA, $tokenA, 'me');
check($disabledKey->getStatusCode() === 401, 'Disabled key response: '.$disabledKey->getContent());
AccountContext::setOwnerId($a->id);
$keyA->update(['is_active' => true]);

$payload = [
    'enquiry_id' => 'safe-smoke-test', 'enquiry_type' => 'admission', 'phone' => '+15550100101',
    'name' => 'Parent', 'variables' => ['student_name' => 'Riya', 'link' => 'reference-1'],
];
check($run($a, $keyA, $tokenA, 'enquiry', $payload, false)->getStatusCode() === 422, 'Missing send consent was accepted.');
$invalid = $run($a, $keyA, $tokenA, 'enquiry', array_replace($payload, ['enquiry_id' => 'invalid-phone', 'phone' => '123']));
check($invalid->getStatusCode() === 400 && $meta->sends === [], 'Invalid phone result '.$invalid->getStatusCode().': '.$invalid->getContent());

AccountContext::setOwnerId($a->id);
$templateA->update(['header_type' => 'IMAGE']);
$missingMedia = $run($a, $keyA, $tokenA, 'enquiry', array_replace($payload, ['enquiry_id' => 'missing-media']));
check($missingMedia->getStatusCode() === 422 && ($json($missingMedia)['error']['code'] ?? null) === 'template_media_unavailable', 'Missing media was not reported.');
AccountContext::setOwnerId($a->id);
$templateA->update(['header_type' => 'TEXT']);
$sent = $run($a, $keyA, $tokenA, 'enquiry', $payload);
check($sent->getStatusCode() === 201, 'Mock WhatsApp send failed: '.$sent->getContent());
$data = $json($sent)['data'];
check($data['status'] === 'accepted' && $data['whatsapp_message_id'] === 'wamid.integration-smoke', 'API acceptance response is incorrect.');
check(count($meta->sends) === 1 && $meta->sends[0][0] === $senderA->id, 'Incorrect sender or duplicate provider call.');
$components = $meta->sends[0][2]['template']['components'];
check(data_get($components, '0.parameters.0.text') === 'Parent'
    && data_get($components, '1.parameters.0.parameter_name') === 'student_name'
    && data_get($components, '2.parameters.0.text') === 'reference-1', 'Template header, body or URL button arguments are incorrect.');
check($run($a, $keyA, $tokenA, 'enquiry', $payload)->getStatusCode() === 409 && count($meta->sends) === 1, 'Duplicate send was not prevented.');
check($run($b, $keyB, $tokenB, 'status', ['message_id' => $data['message_id']])->getStatusCode() === 404, 'Message status leaked across workspaces.');
$status = $run($a, $keyA, $tokenA, 'status', ['message_id' => $data['message_id']]);
check(($json($status)['data']['status'] ?? null) === 'accepted', 'Message status did not reflect acceptance.');

AccountContext::setOwnerId($a->id);
ApiMessageTracking::applyProviderStatus($data['whatsapp_message_id'], 'delivered', []);
$audit = EnquiryApiLog::query()->where('enquiry_id', 'test:'.$sent->headers->get('X-Request-ID'))->firstOrFail();
check($audit->status === 'completed' && $audit->duration_ms !== null && $audit->phone === $payload['phone'], 'API test audit metadata is missing or was overwritten by a delivery callback.');
$status = $run($a, $keyA, $tokenA, 'status', ['message_id' => $data['message_id']]);
check(($json($status)['data']['status'] ?? null) === 'delivered', 'Provider delivery callback did not update message status.');
$reports = $json($visit($a, 'GET', '/api/app/api-reports?records=tests'));
check($reports['summary']['completed'] > 0 && ! in_array($keyB->id, array_column($reports['report']['data'], 'api_key_id'), true), 'API test report omitted audits or leaked another application.');
check(! str_contains(json_encode($reports), $tokenA), 'Plaintext API key leaked in reports.');

$rotatePath = "/api/app/api-keys/{$keyA->id}/rotate";
check($visit($b, 'POST', $rotatePath)->getStatusCode() === 404, 'Another workspace could replace the key.');
$rotation = $visit($a, 'POST', $rotatePath);
$replacement = $json($rotation);
check($rotation->getStatusCode() === 200 && $rotation->headers->hasCacheControlDirective('no-store'), 'Key replacement failed.');
check($replacement['data']['id'] === $keyA->id && !isset($replacement['data']['key_hash']), 'Key replacement changed the application or exposed its hash.');
check($run($a, $keyA, $tokenA, 'me')->getStatusCode() === 401, 'The old key remained usable.');
check($run($a, $keyA, $replacement['token'], 'me')->getStatusCode() === 200, 'The replacement key could not authenticate.');
check($json($run($a, $keyA, $replacement['token'], 'types'))['data'] === ['admission'], 'Replacing the key removed its mapping.');


// Har published method ko real route aur asli permission middleware se test karta hai.
$bearer = fn (string $token, string $method, string $path, array $payload = [], ?User $sessionUser = null) => $visit(
    $sessionUser, $method, $path, $payload, [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ORIGIN' => 'http://localhost',
        'HTTP_SEC_FETCH_SITE' => 'same-origin',
    ],
);
$activeToken = $replacement['token'];
$setScopes = function (array $scopes) use ($keyA): void {
    ApiKey::withoutGlobalScope('account')->whereKey($keyA->id)->update(['scopes' => json_encode($scopes, JSON_THROW_ON_ERROR)]);
};
$setScopes(ApiKey::SCOPES);

AccountContext::setOwnerId($a->id);
$plainTemplate = MessageTemplate::create([
    'name' => 'general_confirmation', 'language' => 'en_US', 'category' => 'UTILITY', 'status' => 'APPROVED',
    'body_text' => 'Thank you for your enquiry.',
]);
$contactId = Contact::query()->where('phone_normalized', '15550100101')->value('id');
$conversationId = $data['conversation_id'];
$messageId = $data['message_id'];
AccountContext::setOwnerId($b->id);
$foreignContact = Contact::create(['name' => 'Other workspace', 'phone' => '+15550100104', 'phone_normalized' => '15550100104']);
check($bearer($activeToken, 'GET', "/api/v1/contacts/{$foreignContact->id}", [], $b)->getStatusCode() === 404, 'Browser workspace overrode the bearer workspace.');
check($bearer($activeToken, 'PATCH', "/api/v1/contacts/{$foreignContact->id}", ['name' => 'Cross-workspace'], $b)->getStatusCode() === 404, 'Cross-workspace contact update was accepted.');

$webhook = ['url' => 'https://webhook.example.test/events', 'events' => ['message.received']];
$createWebhook = $bearer($activeToken, 'POST', '/api/v1/webhooks', $webhook);
check($createWebhook->getStatusCode() === 201, 'Could not create an authorized webhook fixture.');
$webhookId = $json($createWebhook)['data']['id'];
$broadcastPayload = [
    'name' => 'General update', 'template_name' => $plainTemplate->name,
    'opt_in_confirmed' => true, 'recipients' => [['to' => '+15550100102']],
];
$broadcast = $bearer($activeToken, 'POST', '/api/v1/broadcasts', $broadcastPayload);
check($broadcast->getStatusCode() === 202, 'Could not create an authorized broadcast fixture: '.$broadcast->getContent());
$broadcastId = $json($broadcast)['data']['broadcast_id'];

foreach ([
    ['/api/v1/conversations/'.$conversationId, 'conversations:read'],
    ['/api/v1/conversations/'.$conversationId.'/messages', 'messages:read'],
    ['/api/v1/broadcasts/'.$broadcastId, 'broadcasts:send'],
    ['/api/v1/webhooks/'.$webhookId, 'webhooks:manage'],
] as [$foreignPath, $scope]) {
    ApiKey::withoutGlobalScope('account')->whereKey($keyB->id)->update(['scopes' => json_encode([$scope], JSON_THROW_ON_ERROR)]);
    check($bearer($tokenB, 'GET', $foreignPath, [], $a)->getStatusCode() === 404, "Resource leaked across workspaces: $foreignPath");
}

$cases = [
    ['GET', 'api/v1/me', '/api/v1/me', null, 200],
    ['GET', 'api/v1/contacts', '/api/v1/contacts', 'contacts:read', 200],
    ['POST', 'api/v1/contacts', '/api/v1/contacts', 'contacts:write', 201, ['phone' => '+15550100105', 'name' => 'New contact']],
    ['GET', 'api/v1/contacts/{contact}', "/api/v1/contacts/$contactId", 'contacts:read', 200],
    ['PATCH', 'api/v1/contacts/{contact}', "/api/v1/contacts/$contactId", 'contacts:write', 200, ['name' => 'Updated contact']],
    ['GET', 'api/v1/conversations', '/api/v1/conversations', 'conversations:read', 200],
    ['GET', 'api/v1/conversations/{conversation}', "/api/v1/conversations/$conversationId", 'conversations:read', 200],
    ['GET', 'api/v1/conversations/{conversation}/messages', "/api/v1/conversations/$conversationId/messages", 'messages:read', 200],
    ['POST', 'api/v1/messages', '/api/v1/messages', 'messages:send', 201, [
        'to' => '+15550100101', 'type' => 'template', 'template' => ['name' => $plainTemplate->name],
    ]],
    ['GET', 'api/v1/enquiry-types', '/api/v1/enquiry-types', 'enquiries:send', 200],
    ['GET', 'api/v1/template-mappings', '/api/v1/template-mappings', 'template-mappings:read', 200],
    ['GET', 'api/v1/templates', '/api/v1/templates', 'templates:read', 200],
    ['GET', 'api/v1/message-status', "/api/v1/message-status?message_id=$messageId", 'messages:read', 200],
    ['POST', 'api/v1/enquiries', '/api/v1/enquiries', 'enquiries:send', 201, array_replace($payload, ['enquiry_id' => 'permissions-matrix'])],
    ['POST', 'api/v1/broadcasts', '/api/v1/broadcasts', 'broadcasts:send', 202, $broadcastPayload],
    ['GET', 'api/v1/broadcasts/{broadcast}', "/api/v1/broadcasts/$broadcastId", 'broadcasts:send', 200],
    ['GET', 'api/v1/webhooks', '/api/v1/webhooks', 'webhooks:manage', 200],
    ['POST', 'api/v1/webhooks', '/api/v1/webhooks', 'webhooks:manage', 201, $webhook],
    ['GET', 'api/v1/webhooks/{webhookEndpoint}', "/api/v1/webhooks/$webhookId", 'webhooks:manage', 200],
    ['PUT', 'api/v1/webhooks/{webhookEndpoint}', "/api/v1/webhooks/$webhookId", 'webhooks:manage', 200, ['is_active' => false]],
    ['PATCH', 'api/v1/webhooks/{webhookEndpoint}', "/api/v1/webhooks/$webhookId", 'webhooks:manage', 200, ['is_active' => true]],
    ['DELETE', 'api/v1/webhooks/{webhookEndpoint}', "/api/v1/webhooks/$webhookId", 'webhooks:manage', 204],
];
$published = [];
foreach (Route::getRoutes() as $route) {
    if (! str_starts_with($route->uri(), 'api/v1/')) {
        continue;
    }
    foreach ($route->methods() as $method) {
        if ($method !== 'HEAD') {
            $published[] = $method.' '.$route->uri();
        }
    }
}
$covered = array_map(fn ($case) => $case[0].' '.$case[1], $cases);
sort($published);
sort($covered);
check($published === $covered, 'External routes changed without updating the permission matrix.');

$sentCount = count($meta->sends);
$queuedCount = array_sum(array_map('count', Queue::pushedJobs()));
$checkAuthorization = function (array $case, string $token, int $expected) use ($bearer, $a): void {
    [$method, $uri, $path] = $case;
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $reply = $bearer($token, $method, $path, $case[5] ?? [], $a);
        $writes = array_filter(DB::getQueryLog(), fn ($query) => in_array(
            strtok(strtolower(ltrim($query['query'])), ' '), ['insert', 'update', 'delete', 'replace'], true
        ));
        check($reply->getStatusCode() === $expected, "$method $uri: expected $expected, got ".$reply->getStatusCode());
        check($expected === 200 || ! $writes, "$method $uri attempted database writes before authorization.");
    } finally {
        DB::disableQueryLog();
    }
};
foreach ($cases as $case) {
    $checkAuthorization($case, '', 401);
    $checkAuthorization($case, 'not-a-valid-key', 401);
}
foreach (['templates:read', 'template-mappings:read'] as $readScope) {
    $setScopes([$readScope]);
    foreach ($cases as $case) {
        $expected = $case[3] === null || $case[3] === $readScope ? 200 : 403;
        $checkAuthorization($case, $activeToken, $expected);
    }
}
$denied = $run($a, $keyA, $activeToken, 'enquiry', array_replace($payload, ['enquiry_id' => 'restricted-test']));
check($denied->getStatusCode() === 403, 'The integration tester bypassed bearer scopes.');
check(! EnquiryApiLog::withoutGlobalScope('account')->where('enquiry_id', 'test:'.$denied->headers->get('X-Request-ID'))->exists(), 'The denied integration test wrote an audit record.');
check(count($meta->sends) === $sentCount && array_sum(array_map('count', Queue::pushedJobs())) === $queuedCount, 'A denied request reached outbound messaging or broadcast dispatch.');

Route::get('/permission-smoke/unscoped', fn () => response()->noContent())->middleware(AuthenticateApiKey::class);
Route::get('/permission-smoke/unknown', fn () => response()->noContent())->middleware(AuthenticateApiKey::class.':invalid_scope');
$setScopes(['templates:read', 'invalid_scope']);
check($bearer($activeToken, 'GET', '/permission-smoke/unscoped')->getStatusCode() === 403, 'An unscoped route failed open.');
check($bearer($activeToken, 'GET', '/permission-smoke/unknown')->getStatusCode() === 403, 'An unknown scope failed open.');
foreach ($cases as $case) {
    [$method, $uri, $path, $scope, $success] = $case;
    $input = $case[5] ?? [];
    $setScopes($scope ? [$scope] : []);
    $reply = $bearer($activeToken, $method, $path, $input);
    check($reply->getStatusCode() === $success, "$method $uri: authorized operation failed with ".$reply->getStatusCode().' '.$reply->getContent());
    if ($method === 'GET') {
        check($reply->headers->hasCacheControlDirective('no-store'), "$method $uri can serve stale authorized data.");
        check($bearer($activeToken, 'HEAD', $path)->getStatusCode() === $success, "HEAD $uri did not follow GET authorization.");
    }
}
$setScopes(['templates:read']);
check($bearer($activeToken, 'GET', '/api/v1/templates')->getStatusCode() === 200, 'Template permission grant did not take effect.');
$setScopes([]);
check($bearer($activeToken, 'GET', '/api/v1/templates')->getStatusCode() === 403, 'Removed template permission was cached.');
check($bearer($activeToken, 'HEAD', '/api/v1/templates')->getStatusCode() === 403, 'HEAD ignored the removed permission.');
$setScopes(['templates:read']);
foreach (['is_active' => false, 'revoked_at' => now(), 'expires_at' => now()->subMinute()] as $field => $value) {
    ApiKey::withoutGlobalScope('account')->whereKey($keyA->id)->update([$field => $value]);
    check($bearer($activeToken, 'GET', '/api/v1/templates')->getStatusCode() === 401, "An unusable key ($field) was accepted.");
    ApiKey::withoutGlobalScope('account')->whereKey($keyA->id)->update([$field => $field === 'is_active' ? true : null]);
}

// Mapping sender selection ko app aur workspace boundaries ke andar verify karta hai.
$mappingPath = "/api/app/api-keys/{$keyA->id}/mappings";
$mappingInput = ['enquiry_type' => 'general_enquiry', 'message_template_id' => $plainTemplate->id];
AccountContext::setOwnerId($a->id);
$otherSender = WhatsappConfig::forOwner($b->id)->firstOrFail();
$options = $json($visit($a, 'GET', '/api/app/api-keys/options'))['data'];
check($options['sender_available'] === true, 'The mapping form cannot discover connection availability.');
check($visit($a, 'POST', $mappingPath, $mappingInput + ['whatsapp_config_id' => $otherSender->id])->getStatusCode() === 422,
    'Mapping creation accepted a sender from another workspace.');
check($visit($a, 'POST', "/api/app/api-keys/{$keyB->id}/mappings", $mappingInput)->getStatusCode() === 404,
    'Another workspace application accepted a mapping.');
$created = $visit($a, 'POST', $mappingPath, $mappingInput);
check($created->getStatusCode() === 201, 'Mapping creation without a sender failed: '.$created->getContent());
$createdMapping = $json($created)['data'];
check($createdMapping['whatsapp_config_id'] === $senderA->id, 'New mapping ignored the application sender.');

$rowPath = $mappingPath.'/'.$createdMapping['id'];
$updated = $visit($a, 'PATCH', $rowPath, array_replace($mappingInput, ['enquiry_type' => 'updated_enquiry']));
check($updated->getStatusCode() === 200 && $json($updated)['data']['whatsapp_config_id'] === $senderA->id,
    'Mapping edit failed to preserve its connected sender.');
check($visit($a, 'PATCH', $rowPath, ['is_active' => false])->getStatusCode() === 200, 'Mapping could not be disabled.');
check($visit($a, 'PATCH', $rowPath, ['is_active' => true])->getStatusCode() === 200, 'Mapping could not be enabled.');

WhatsappConfig::forOwner($a->id)->whereKey($senderA->id)->update(['status' => 'disconnected']);
check($visit($a, 'PATCH', $rowPath, $mappingInput)->getStatusCode() === 422, 'An edit used a disconnected sender.');
check($visit($a, 'POST', $mappingPath, array_replace($mappingInput, ['enquiry_type' => 'no_connection']))->getStatusCode() === 422,
    'Mapping without a connection fell back to another workspace.');
check($visit($a, 'DELETE', $rowPath)->getStatusCode() === 200, 'Mapping delete failed.');

echo count($cases)." external method/route cases passed with restricted, missing, invalid and authorized keys.
";
echo "API integration smoke tests passed (isolated database, mocked WhatsApp and queue).
";


// Exercise actual database queue storage and worker execution alongside the mocked provider.
Queue::swap($realQueue);
config([
    'app.key' => 'base64:'.base64_encode(random_bytes(32)),
    'queue.default' => 'database',
    'queue.connections.database.connection' => 'sqlite',
    'queue.connections.database.queue' => 'default',
]);
AccountContext::setOwnerId($a->id);
WhatsappConfig::forOwner($a->id)->whereKey($senderA->id)->update(['status' => 'connected']);
$conversation = App\Models\Conversation::query()->firstOrFail();
$conversation->update(['last_inbound_at' => now()]);
$service = app(App\Services\MessagingService::class);
$before = count($meta->sends);
$input = ['content_type' => 'text', 'content_text' => 'Queued inbox smoke', 'idempotency_key' => 'inbox-deploy-smoke'];
$message = $service->send($conversation, $input, $a->id, queued: true);
check($message->status === 'queued' && count($meta->sends) === $before, 'The inbox request submitted to WhatsApp inline.');
check($service->send($conversation, $input, $a->id, queued: true)->id === $message->id, 'Inbox retry duplicated the row.');
check(DB::table('jobs')->count() === 1, 'Inbox retry duplicated the queued job.');
check(! str_contains(DB::table('jobs')->value('payload'), $input['content_text']), 'The inbox job payload is not encrypted.');
try {
    $service->send($conversation, array_replace($input, ['content_text' => 'Changed']), $a->id, queued: true);
    throw new RuntimeException('Inbox reused an idempotency key with changed content.');
} catch (App\Exceptions\MessagingException $failure) {
    check($failure->status === 409, 'Changed content did not return a conflict.');
}
Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
AccountContext::setOwnerId($a->id);
check($message->refresh()->status === 'sent' && count($meta->sends) === $before + 1, 'Database worker did not submit the queued message exactly once.');
$interrupted = $service->send($conversation, array_replace($input, ['idempotency_key' => 'inbox-deploy-interrupted']), $a->id, queued: true);
$interrupted->update(['status' => 'sending']);
DB::table('jobs')->update(['attempts' => 1]);
Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
AccountContext::setOwnerId($a->id);
check($interrupted->refresh()->status === 'pending' && count($meta->sends) === $before + 1, 'A worker retried a send whose provider outcome was unknown.');
$jobCount = DB::table('jobs')->count();
try {
    DB::transaction(function () use ($service, $conversation, $input, $a) {
        $service->send($conversation, array_replace($input, ['idempotency_key' => 'inbox-deploy-rollback']), $a->id, queued: true);
        throw new LogicException('Smoke test rollback');
    });
} catch (LogicException $failure) {
    check($failure->getMessage() === 'Smoke test rollback', $failure->getMessage());
}
check(DB::table('jobs')->count() === $jobCount && ! App\Models\Message::where('idempotency_key', 'inbox-deploy-rollback')->exists(),
    'The message and database job did not roll back together.');
echo "Database inbox queue, encrypted payload, retry, and atomic rollback checks passed.\n";


AccountContext::setOwnerId($a->id);
$variants = [
    ['name' => 'performance_variant', 'language' => 'en_US', 'status' => 'APPROVED',
        'components' => [['type' => 'BODY', 'text' => 'English']]],
    ['name' => 'performance_variant', 'language' => 'hi', 'status' => 'APPROVED',
        'components' => [['type' => 'BODY', 'text' => 'Hindi']]],
];
$lifecycle = app(App\Services\TemplateLifecycleService::class);
$lifecycle->syncRemoteItems($senderA, $variants);
$hindi = MessageTemplate::where('name', 'performance_variant')->where('language', 'hi')->firstOrFail();
$hello = $service->send($conversation, [
    'content_type' => 'template', 'template_name' => 'performance_variant',
    'template_language' => 'hi', 'idempotency_key' => 'template-language-smoke',
], $a->id, queued: true);
check($hello->template->id === $hindi->id && $hello->template->body_text === 'Hindi', 'Template relation linked a different language.');
$batch = App\Models\Message::with('template')->whereKey($hello->id)->firstOrFail();
check($batch->template->id === $hindi->id, 'Eager template loading selected the wrong variant.');
AccountContext::runFor($b->id, function () use ($hindi) {
    $other = new App\Models\Message(['owner_id' => AccountContext::currentOwnerId(), 'message_template_id' => $hindi->id]);
    check($other->template === null, 'A template from another workspace was resolved.');
});

$items = array_map(fn ($index) => [
    'name' => 'bulk_timing_'.$index, 'language' => 'en_US', 'status' => 'APPROVED',
    'components' => [['type' => 'BODY', 'text' => 'Imported content']],
], range(1, 120));
DB::enableQueryLog();
DB::flushQueryLog();
foreach ($items as $item) {
    $lifecycle->syncRemoteItem($senderA, $item);
}
$individual = count(DB::getQueryLog());
DB::flushQueryLog();
check($lifecycle->syncRemoteItems($senderA, $items) === 120, 'Bulk sync lost template variants.');
$bulkQueries = DB::getQueryLog();
$bulk = count($bulkQueries);
check(collect($bulkQueries)->every(fn (array $entry) => str_starts_with(strtolower($entry['query']), 'select')),
    'Sync rewrote templates with unchanged content.');
DB::disableQueryLog();
check($bulk <= 2 && $individual > $bulk, 'Bulk sync generated unnecessary SQL statements.');
$paginated = $visit($a, 'GET', '/api/app/whatsapp/templates?per_page=1&search=performance_variant');
check($paginated->getStatusCode() === 200, 'Template list could not paginate: '.$paginated->getContent());
$page = $json($paginated);
check(count($page['data']) === 1 && $page['next_cursor'] && $page['facets']['tabs']['total'] === 2, 'Template search, pagination or counts were incorrect.');
$next = $json($visit($a, 'GET', '/api/app/whatsapp/templates?per_page=1&search=performance_variant&cursor='.rawurlencode($page['next_cursor'])));
check(count($next['data']) === 1 && $next['data'][0]['id'] !== $page['data'][0]['id'], 'Template pagination duplicated a variant.');
check($visit($b, 'GET', '/api/app/whatsapp/templates/'.$hindi->id)->getStatusCode() === 404, 'Template detail exposed another workspace.');

$old = App\Models\Message::forOwner($a->id)->findOrFail($message->id);
App\Models\Message::forOwner($a->id)->whereKey($old->id)->update(['updated_at' => now()->subMinutes(3)]);
$delta = $visit($a, 'GET', '/api/app/realtime/sync?'.http_build_query([
    'conversation_id' => $conversation->id,
    'after_id' => $hello->id,
    'oldest_id' => $old->id,
    'since' => now()->subMinute()->toISOString(),
    'message_since' => now()->subMinutes(5)->toISOString(),
    'skip_conversations' => 'true',
    'skip_messages' => 'false',
]));
check($delta->getStatusCode() === 200, 'Realtime sync rejected independent watermarks.');
check(collect($json($delta)['messages'])->contains(fn ($row) => (int) $row['id'] === (int) $old->id),
    'A status update outside the inbox watermark disappeared from a still-cached thread.');
$contacts = $visit($a, 'GET', '/api/app/contacts?per_page=1');
check($contacts->getStatusCode() === 200, 'Contact list could not use the workspace-safe conversation join: '.$contacts->getContent());

echo "Template variant, pagination, contact join and independent realtime watermark checks passed.\n";
echo "Measured template synchronization for 120 fixtures: {$individual} individual SQL statements, {$bulk} batched reads, 0 writes for unchanged templates.\n";


AccountContext::setOwnerId($a->id);
Illuminate\Support\Facades\Storage::fake('local');
$bin = Illuminate\Http\UploadedFile::fake()->image('fixture.png', 5, 5);
$attachment = $service->send($conversation, [
    'content_type' => 'image', 'file' => $bin, 'idempotency_key' => 'image-queue-smoke',
], $a->id, queued: true);
$staged = Illuminate\Support\Facades\Storage::disk('local')->files('outgoing-message-uploads');
check($attachment->status === 'queued' && count($staged) === 1 && $meta->uploads === [], 'Media was not staged privately before the request returned.');
Artisan::call('queue:work', ['connection' => 'database', '--once' => true]); // The earlier queued Hindi template.
Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
AccountContext::setOwnerId($a->id);
check($attachment->refresh()->status === 'sent' && (string) $attachment->media_url === '100010'
    && count($meta->uploads) === 1 && $meta->uploads[0][0] === 'fixture.png', 'The worker did not upload the staged attachment once.');
check(Illuminate\Support\Facades\Storage::disk('local')->files('outgoing-message-uploads') === [], 'The worker left its staged upload behind.');

$migration = require __DIR__.'/../database/migrations/2026_12_09_150000_link_messages_to_template_variants.php';
$messageCount = DB::table('messages')->count();
$migration->down();
check(! Illuminate\Support\Facades\Schema::hasColumn('messages', 'message_template_id')
    && DB::table('messages')->count() === $messageCount, 'Template relationship rollback removed historical messages.');
$migration->up();
check(DB::table('messages')->where('id', $hello->id)->value('message_template_id') === null,
    'The historical backfill guessed a language for an ambiguous name.');
echo "Staged attachment, cleanup, and reversible historical-template migration checks passed.\n";
