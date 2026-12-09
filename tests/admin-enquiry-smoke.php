<?php

require __DIR__.'/api-integration-smoke.php';

use App\Models\ApiKey;
use App\Models\EnquiryApiLog;
use App\Models\EnquiryTemplateMapping;
use App\Models\MessageTemplate;
use App\Models\TestEnquiry;
use App\Services\ApiMessageTracking;
use App\Support\AccountContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

$app->make(Illuminate\Foundation\Vite::class)->useHotFile(__DIR__.'/nonexistent-hot-file');
Blade::directive('vite', static fn () => ''); // Keep HTTP tests independent of the frontend build.
AccountContext::setOwnerId($a->id);
ApiKey::forOwner($a->id)->whereKey($keyA->id)->update(['scopes' => json_encode(['enquiries:send']), 'is_active' => true]);
$variant = MessageTemplate::create([
    'name' => 'admin_form_fixture', 'language' => 'en_US', 'status' => 'APPROVED',
    'category' => 'UTILITY', 'body_text' => 'Hello {{1}}, email {{2}} for {{3}}.',
]);
EnquiryTemplateMapping::create([
    'api_key_id' => $keyA->id, 'message_template_id' => $variant->id,
    'whatsapp_config_id' => $senderA->id, 'enquiry_type' => 'form_fixture',
    'template_name' => $variant->name, 'template_language' => $variant->language,
    'variable_map' => ['body.1' => 'name', 'body.2' => 'variables.email', 'body.3' => 'course'], 'is_active' => true,
]);
EnquiryTemplateMapping::create([
    'api_key_id' => $keyA->id, 'message_template_id' => $variant->id,
    'whatsapp_config_id' => $senderA->id, 'enquiry_type' => 'hidden_fixture',
    'template_name' => $variant->name, 'template_language' => $variant->language,
    'variable_map' => [], 'is_active' => true,
]);

$admin = '/api/app/admin-enquiry-form';
check($visit(null, 'GET', $admin)->getStatusCode() === 401, 'A guest could read enquiry records.');
check($visit($a, 'PUT', $admin, ['enabled' => true, 'api_key_id' => $keyB->id])->getStatusCode() === 422, 'Another workspace key was enabled.');
$config = $visit($a, 'PUT', $admin, ['enabled' => true, 'api_key_id' => $keyA->id]);
check($config->getStatusCode() === 200, 'Form could not be enabled: '.$config->getContent());
$url = parse_url($json($config)['form']['url'], PHP_URL_PATH);
check(is_string($url) && ! str_contains($config->getContent(), $tokenA), 'The form configuration leaked an API key.');

$page = $visit(null, 'GET', $url);
check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Admin Enquiry Form')
    && ! str_contains($page->getContent(), $tokenA), 'A guest could not load the public form safely.');
preg_match('/data-proof="([^"]+)"/', $page->getContent(), $matches);
check(! empty($matches[1]), 'Form session proof was not rendered.');
$cookies = [];
foreach ($page->headers->getCookies() as $cookie) {
    $cookies[$cookie->getName()] = $cookie->getValue();
}
$types = $json($visit(null, 'GET', $url.'/types'));
check(in_array('form_fixture', $types['data'], true) && ! in_array('hidden_fixture', $types['data'], true), 'Types exposed an incomplete mapping.');
check($types['fields']['form_fixture'] === ['name', 'variables.email', 'course'], 'The form did not get dynamic API fields.');

$basePath = '/whatsapp_CRM/public';
$subdirectoryRequest = static fn (string $path) => Request::create('http://localhost'.$basePath.$path, 'GET', [], [], [], [
    'SCRIPT_NAME' => $basePath.'/index.php',
    'SCRIPT_FILENAME' => public_path('index.php'),
]);
$subdirectoryPage = $kernel->handle($subdirectoryRequest($url));
preg_match('/data-endpoint="([^"]+)"/', $subdirectoryPage->getContent(), $endpoint);
check($subdirectoryPage->getStatusCode() === 200 && ($endpoint[1] ?? null) === $basePath.$url,
    'The public form endpoint dropped its installation subdirectory.');
$subdirectoryTypes = $kernel->handle($subdirectoryRequest(substr($endpoint[1], strlen($basePath)).'/types'));
check($subdirectoryTypes->getStatusCode() === 200 && $json($subdirectoryTypes) === $types,
    'The public form could not load enquiry types from its installation subdirectory.');

$submit = function (array $input) use ($kernel, $url, $cookies, $matches) {
    Auth::forgetGuards();
    $request = Request::create($url.'/submit', 'POST', $input, $cookies, [], [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ENQUIRY_FORM' => $matches[1],
    ]);
    return $kernel->handle($request);
};
$input = [
    'consent' => true, 'name' => 'Form Fixture Visitor', 'phone' => '+919876543211',
    'enquiry_id' => (string) Str::uuid(), 'enquiry_type' => 'form_fixture', 'course' => 'Biology',
    'variables' => ['email' => 'visitor@example.test', 'ignored' => 'Not mapped'],
];
sleep(2);
check($submit(array_replace($input, ['consent' => false]))->getStatusCode() === 422, 'Consent was not enforced.');
check($submit(array_replace($input, ['website' => 'spam.example.test']))->getStatusCode() === 422, 'Honeypot was ignored.');
check($submit(array_replace($input, ['variables' => []]))->getStatusCode() === 422, 'A required mapped email was not enforced.');
$provider = new class($meta) extends App\Services\MetaCloudApiService {
    public bool $reject = false;
    public function __construct(private App\Services\MetaCloudApiService $fixture) {}

    public function sendMessage(App\Models\WhatsappConfig $config, string $to, array $payload): array
    {
        check(TestEnquiry::query()->where('phone', '+'.ltrim($to, '+'))->where('status', 'sending')->exists(),
            'WhatsApp was called before the submission was saved.');
        if ($this->reject) {
            throw new App\Exceptions\MetaApiException('Mock provider rejection', 400);
        }
        return $this->fixture->sendMessage($config, $to, $payload);
    }
};
$app->instance(App\Services\MetaCloudApiService::class, $provider);
$before = count($meta->sends);
$sent = $submit($input);
check($sent->getStatusCode() === 200, 'Valid enquiry failed: '.$sent->getContent());
$reference = 'form-'.$input['enquiry_id'];
$record = TestEnquiry::forOwner($a->id)->where('enquiry_id', $reference)->firstOrFail();
check($record->name === $input['name'] && $record->email === 'visitor@example.test'
    && $record->template_name === $variant->name && $record->template_language === 'en_US' && $record->message_id
    && $record->consent_at && ! data_get($record->form_data, 'payload.variables.ignored'), 'Saved enquiry details or message linkage were incorrect.');
check(count($meta->sends) === $before + 1 && data_get(end($meta->sends), '2.template.name') === $variant->name,
    'The existing API did not send the expected mapped template.');
check($submit($input)->getStatusCode() === 200 && count($meta->sends) === $before + 1, 'Retry duplicated a send.');
check($submit(array_replace($input, ['enquiry_id' => (string) Str::uuid()]))->getStatusCode() === 409, 'A second ID bypassed duplicate protection.');

AccountContext::runFor($a->id, function () use ($reference) {
    $log = EnquiryApiLog::where('enquiry_id', $reference)->firstOrFail();
    ApiMessageTracking::applyProviderStatus($log->whatsapp_message_id, 'delivered', []);
});
$listed = $json($visit($a, 'GET', $admin.'?status=delivered&type=form_fixture&q=Form%20Fixture'));
check($listed['totals']['successful'] === 1 && $listed['records']['total'] === 1
    && $listed['records']['data'][0]['status'] === 'delivered', 'Admin list did not show the actual provider status.');
check($json($visit($b, 'GET', $admin))['records']['total'] === 0, 'Another workspace could read the submission.');
$provider->reject = true;
$failed = array_replace($input, ['enquiry_id' => (string) Str::uuid(), 'phone' => '+919876543212']);
check($submit($failed)->getStatusCode() >= 400, 'A provider rejection appeared as a success.');
$failure = TestEnquiry::forOwner($a->id)->where('enquiry_id', 'form-'.$failed['enquiry_id'])->firstOrFail();
check($failure->status === 'failed' && filled($failure->error_message), 'The API failure was not persisted.');
check($visit($a, 'PUT', $admin, ['enabled' => false])->getStatusCode() === 200
    && $visit(null, 'GET', $url)->getStatusCode() === 404
    && $submit($input)->getStatusCode() === 404, 'Disabling the form did not close the shared link.');
echo "Admin Enquiry Form public routing, key isolation, dynamic fields, consent, persistence, live status tracking, and deduplication passed (mocked WhatsApp).\n";
