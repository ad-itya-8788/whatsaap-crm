<?php

use App\Models\MessageTemplate;
use App\Services\MetaCloudApiService;
use App\Services\TemplateApprovalPayload;
use App\Services\TemplateSendBuilder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

require __DIR__.'/api-integration-smoke.php';

$approval = new TemplateApprovalPayload;
$build = fn (array $overrides = []) => $approval->build(new MessageTemplate($overrides + [
    'name' => 'template_regression', 'language' => 'en_US', 'category' => 'UTILITY', 'body_text' => 'Your order is ready.',
]));
$invalid = function (array $overrides, string $field) use ($build): void {
    try {
        $build($overrides);
        check(false, "Invalid template accepted: {$field}");
    } catch (ValidationException $failure) {
        check(isset($failure->errors()[$field]), "Missing validation at {$field}");
    }
};

check($build()['components'] === [['type' => 'BODY', 'text' => 'Your order is ready.']], 'Plain body has unexpected fields.');
$positionals = $build([
    'body_text' => 'Hello {{1}}, order {{2}} is ready.', 'header_type' => 'TEXT', 'header_content' => 'Store {{1}}',
    'sample_values' => [2 => 'A123', 1 => 'Aditi', '_header' => [1 => 'North']],
]);
check($positionals['parameter_format'] === 'POSITIONAL' && $positionals['components'][1]['example'] === ['body_text' => [['Aditi', 'A123']]]
    && $positionals['components'][0]['example'] === ['header_text' => ['North']], 'Incorrect positional examples.');
$named = [
    'category' => 'MARKETING', 'body_text' => 'Hello {{customer}}, claim {{offer}} today.',
    'header_type' => 'TEXT', 'header_content' => 'Shop {{store}}',
    'sample_values' => ['offer' => '15% off', 'customer' => 'Aditi', '_header' => ['store' => 'North']],
    'buttons' => [
        'Later',
        ['type' => 'URL', 'text' => 'Shop', 'url' => 'https://example.test/shop'],
        ['type' => 'URL', 'text' => 'Claim', 'url' => 'https://example.test/deals/{{1}}', 'example' => ['https://example.test/deals/abc']],
        ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'phone_number' => '+14155550123'],
        ['type' => 'COPY_CODE', 'example' => ['SAVE15']],
    ],
];
$namedPayload = $build($named);
check($namedPayload['parameter_format'] === 'NAMED'
    && $namedPayload['components'][0]['example'] === ['header_text_named_params' => [['param_name' => 'store', 'example' => 'North']]]
    && $namedPayload['components'][1]['example'] === ['body_text_named_params' => [
        ['param_name' => 'customer', 'example' => 'Aditi'], ['param_name' => 'offer', 'example' => '15% off'],
    ]], 'Incorrect named examples.');
check($namedPayload['components'][2]['buttons'] === [
    ['type' => 'QUICK_REPLY', 'text' => 'Later'], $named['buttons'][1], $named['buttons'][2], $named['buttons'][3], $named['buttons'][4],
], 'Structured buttons changed.');
check($build(['header_type' => 'TEXT', 'header_content' => 'Store update'])['components'][0] === [
    'type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Store update',
], 'Static header has unexpected fields.');
foreach (['IMAGE', 'VIDEO', 'DOCUMENT'] as $type) {
    check($build(['header_type' => $type, 'header_handle' => '4::mock_approval_handle'])['components'][0] === [
        'type' => 'HEADER', 'format' => $type, 'example' => ['header_handle' => ['4::mock_approval_handle']],
    ], 'Media approval payload mismatch.');
}
$auth = [
    'category' => 'AUTHENTICATION', 'body_text' => null,
    'sample_values' => ['_authentication' => ['add_security_recommendation' => true, 'code_expiration_minutes' => 5]],
    'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy Code']],
];
check($build($auth)['components'] === [
    ['type' => 'BODY', 'add_security_recommendation' => true],
    ['type' => 'FOOTER', 'code_expiration_minutes' => 5],
    ['type' => 'BUTTONS', 'buttons' => $auth['buttons']],
], 'Authentication approval payload mismatch.');
$otpSend = (new TemplateSendBuilder)->components(new MessageTemplate($auth), ['body' => ['325710']]);
check($otpSend[0]['parameters'] === [['type' => 'text', 'text' => '325710']]
    && $otpSend[1]['sub_type'] === 'url' && $otpSend[1]['parameters'][0]['text'] === '325710', 'OTP send did not reuse the code.');
$invalid(['body_text' => 'Hello {{1}}, your order is ready.'], 'sample_values.1');
$invalid(['body_text' => 'Hello {{2}}, your order is ready.'], 'body_text');
$invalid(['body_text' => 'Hello {{person}}, your order is ready.', 'header_type' => 'TEXT', 'header_content' => 'Store {{1}}'], 'body_text');
$invalid(['body_text' => 'Hello {{{1}}}, your order is ready.', 'sample_values' => [1 => 'Aditi']], 'body_text');
$invalid(['footer_text' => 'Reference {{1}}'], 'footer_text');
$invalid(['header_type' => 'IMAGE', 'header_handle' => '123456789'], 'header_data.handle');
$invalid(['buttons' => [['type' => 'COPY_CODE', 'example' => ['SAVE']]]], 'buttons.0');
$invalid(['buttons' => [['type' => 'URL', 'text' => 'View', 'url' => 'https://example.test/{{1}}']]], 'buttons.0.example');

$app->instance(MetaCloudApiService::class, new MetaCloudApiService);
$remoteItem = ['id' => '987654321', 'status' => 'APPROVED'] + $namedPayload;
$posted = [];
Http::fake(function (Request $request) use (&$posted, $remoteItem) {
    if (! str_contains($request->url(), '/message_templates')) {
        return null;
    }
    if ($request->method() === 'GET') {
        return Http::response(['data' => [$remoteItem]]);
    }
    $posted[] = $request->data();
    if ($request['name'] === 'failed_template') {
        return Http::response(['error' => [
            'message' => 'Invalid parameter access_token=secret-token',
            'code' => 100, 'error_subcode' => 2388043, 'error_user_msg' => 'Provide a valid example.', 'fbtrace_id' => 'trace-fixture',
        ]], 400);
    }
    return Http::response(['id' => $request['name'] === 'authentication_regression' ? '987654322' : $remoteItem['id'], 'status' => 'PENDING']);
});

$path = '/api/app/whatsapp/templates';
$templatePageHeaders = [
    'HTTP_X_INERTIA' => 'true',
    'HTTP_X_INERTIA_VERSION' => app(App\Http\Middleware\HandleInertiaRequests::class)
        ->version(Illuminate\Http\Request::create('/templates/create')) ?? '',
];
$libraryPage = $visit($a, 'GET', '/templates', [], $templatePageHeaders);
check($libraryPage->getStatusCode() === 200 && in_array('hi', $json($libraryPage)['props']['templateLanguages'] ?? [], true),
    'The template library did not receive the editor languages for client-side creation.');
$newEditor = $visit($a, 'GET', '/templates/create', [], $templatePageHeaders);
check($newEditor->getStatusCode() === 200 && $json($newEditor)['component'] === 'TemplatesPage'
    && $json($newEditor)['props']['templateEditor'] === 'create'
    && empty($json($newEditor)['props']['templateId'])
    && in_array('hi', $json($newEditor)['props']['templateLanguages'], true),
    'The New Template route did not open a blank editor with available languages.');
$draft = ['name' => $namedPayload['name'], 'category' => 'MARKETING', 'language' => 'en_US',
    'body_text' => $named['body_text'], 'buttons' => $named['buttons'], 'sample_values' => array_diff_key($named['sample_values'], ['_header' => true]),
    'header_data' => ['type' => 'TEXT', 'text' => $named['header_content'], 'samples' => $named['sample_values']['_header']],
];
$created = $visit($a, 'POST', $path, $draft);
check($created->getStatusCode() === 201, 'Draft creation failed: '.$created->getContent());
$id = $json($created)['id'];
$edit = $visit($a, 'GET', "/templates/{$id}/edit", [], $templatePageHeaders);
check($edit->getStatusCode() === 200 && (string) $json($edit)['props']['templateId'] === (string) $id, 'The saved draft editor route did not open.');
$readDraft = $visit($a, 'GET', "{$path}/{$id}");
check($readDraft->getStatusCode() === 200 && $json($readDraft)['body_text'] === $draft['body_text'], 'The editor could not fetch the draft.');
$updatedDraft = $visit($a, 'PATCH', "{$path}/{$id}", ['footer_text' => 'Contact our team']);
check($updatedDraft->getStatusCode() === 200 && $json($updatedDraft)['footer_text'] === 'Contact our team', 'The draft edit did not persist.');
check($visit($a, 'PATCH', "{$path}/{$id}", ['footer_text' => null])->getStatusCode() === 200, 'The draft footer could not be cleared.');
check($visit($a, 'POST', $path, $draft)->getStatusCode() === 422, 'Duplicate language variant allowed.');
check($visit($a, 'POST', $path, ['language' => 'hi'] + $draft)->getStatusCode() === 201, 'Other language variant rejected.');
check($visit($b, 'POST', $path, $draft)->getStatusCode() === 201, 'Other workspace rejected.');
check($visit($b, 'POST', "{$path}/{$id}/submit")->getStatusCode() === 404, 'Cross-workspace submission permitted.');
$submitted = $visit($a, 'POST', "{$path}/{$id}/submit");
check($submitted->getStatusCode() === 200 && $json($submitted)['status'] === 'PENDING', 'Submission failed: '.$submitted->getContent());
check(count($posted) === 1 && $posted[0] === $namedPayload, 'Exact outgoing Meta JSON differs.');
check($visit($a, 'POST', "{$path}/{$id}/submit")->getStatusCode() === 422 && count($posted) === 1, 'Repeat submission reached Meta.');

$incomplete = $visit($a, 'POST', $path, [
    'name' => 'incomplete_draft', 'language' => 'en_US', 'category' => 'UTILITY',
    'body_text' => 'Hello {{1}}, your order is ready.', 'header_data' => ['type' => 'IMAGE'],
]);
check($incomplete->getStatusCode() === 201, 'An incomplete approval sample prevented draft save.');
$incompleteId = $json($incomplete)['id'];
$invalidSubmit = $visit($a, 'POST', "{$path}/{$incompleteId}/submit");
check($invalidSubmit->getStatusCode() === 422 && isset($json($invalidSubmit)['errors']['header_data.handle'])
    && count($posted) === 1, 'Incomplete draft reached Meta or lacked field errors.');
check($visit($a, 'DELETE', "{$path}/{$incompleteId}")->getStatusCode() === 204, 'An unused local fixture draft could not be deleted.');

$bad = $visit($a, 'POST', $path, ['name' => 'failed_template'] + $draft);
$badId = $json($bad)['id'];
$failure = $visit($a, 'POST', "{$path}/{$badId}/submit");
$error = $json($failure);
check($failure->getStatusCode() === 422 && ($error['meta_error']['subcode'] ?? null) === 2388043
    && $error['message'] === 'Provide a valid example.' && ! str_contains($failure->getContent(), 'secret-token'), 'Meta error detail or redaction failed.');
check(MessageTemplate::withoutGlobalScopes()->findOrFail($badId)->status === 'DRAFT', 'Rejected request advanced draft status.');
check($visit($a, 'POST', "{$path}/sync")->getStatusCode() === 200, 'Template sync failed.');
$synced = MessageTemplate::withoutGlobalScopes()->findOrFail($id);
check($synced->status === 'APPROVED' && $synced->buttons === $namedPayload['components'][2]['buttons']
    && $synced->sample_values['_header'] === ['store' => 'North']
    && $synced->sample_values['customer'] === 'Aditi', 'Sync lost named samples, status, or structured buttons.');

$status = $visit($a, 'GET', "{$path}?status_ids[]={$id}");
check($status->getStatusCode() === 200 && $json($status)['data'][0]['status'] === 'APPROVED'
    && ! isset($json($status)['data'][0]['body_text']), 'Lightweight status refresh returned the wrong data.');
check($json($visit($b, 'GET', "{$path}?status_ids[]={$id}"))['data'] === [], 'Status refresh leaked another workspace.');
check($visit($a, 'PATCH', "{$path}/{$id}", ['footer_text' => 'Cannot edit'])->getStatusCode() === 422
    && $visit($a, 'DELETE', "{$path}/{$id}")->getStatusCode() === 409, 'A Meta-managed record could be changed locally.');
$revision = $json($visit($a, 'GET', "{$path}/{$id}?revision=1"));
check($revision['revision_name'] === $namedPayload['name'].'_v2' && $revision['buttons'] === $synced->buttons,
    'Revision did not keep content or allocate a new name.');
$lifecycle = $app->make(App\Services\TemplateLifecycleService::class);
$lifecycle->syncFromWebhook($senderA, 'message_template_status_update', ['event' => 'IN_REVIEW',
    'message_template_id' => $synced->meta_template_id, 'message_template_name' => $synced->name,
    'message_template_language' => $synced->language]);
check($synced->fresh()->status === 'IN_REVIEW', 'Meta IN_REVIEW was ignored.');

$authDraft = $visit($a, 'POST', $path, [
    'name' => 'authentication_regression', 'language' => 'en_US', 'category' => 'AUTHENTICATION',
    'authentication' => $auth['sample_values']['_authentication'], 'buttons' => $auth['buttons'],
]);
check($authDraft->getStatusCode() === 201 && str_contains($json($authDraft)['body_text'], '{{1}}'), 'Authentication draft creation failed.');
$authId = $json($authDraft)['id'];
check($visit($a, 'POST', "{$path}/{$authId}/submit")->getStatusCode() === 200
    && $posted[array_key_last($posted)]['components'] === $build($auth)['components'], 'Authentication approval payload changed during submission.');

$broadcast = $app->make(App\Services\BroadcastService::class);
$contact = new App\Models\Contact(['name' => 'Aditi']);
$broadcastParams = $broadcast->templateVariables($synced, $contact, ['body' => [
    'customer' => ['source' => 'field', 'value' => 'name'],
    'offer' => ['source' => 'static', 'value' => '15% off'],
]]);
check($broadcastParams === ['customer' => 'Aditi', 'offer' => '15% off'], 'Broadcast personalization lost named parameters.');
$sendComponents = (new TemplateSendBuilder)->components($synced, [
    'body' => $broadcastParams, 'header_text' => 'North', 'button_params' => [2 => 'abc', 4 => 'SAVE15'],
]);
check($sendComponents[0]['parameters'] === [['type' => 'text', 'text' => 'North', 'parameter_name' => 'store']]
    && $sendComponents[1]['parameters'] === [
        ['type' => 'text', 'text' => 'Aditi', 'parameter_name' => 'customer'],
        ['type' => 'text', 'text' => '15% off', 'parameter_name' => 'offer'],
    ] && $sendComponents[2]['index'] === '2' && $sendComponents[3]['index'] === '4', 'Approved send components lost parameter names or positions.');

$lifecycle->syncFromWebhook($senderA, 'message_template_status_update', [
    'event' => 'APPROVED', 'message_template_id' => $synced->meta_template_id,
    'message_template_name' => $synced->name, 'message_template_language' => $synced->language,
]);
$contact = App\Models\Contact::forOwner($a->id)->firstOrFail();
$sendPath = "{$path}/{$id}/send";
$sendData = ['contact_id' => $contact->id, 'variables' => $broadcastParams, 'header_text' => 'North',
    'button_params' => [2 => 'abc', 4 => 'SAVE15'], 'idempotency_key' => 'template-library-smoke-send'];
$metaSend = null;
Http::fake(function (Request $request) use (&$metaSend) {
    if (str_contains($request->url(), '/100001/messages')) {
        $metaSend = $request->data();
        return Http::response(['messages' => [['id' => 'wamid.template-library-smoke', 'message_status' => 'accepted']]]);
    }
    return null;
});
$invalidParameters = $visit($a, 'POST', $sendPath, ['variables' => [], 'idempotency_key' => 'missing-template-parameters'] + $sendData);
check($invalidParameters->getStatusCode() === 422 && str_contains($json($invalidParameters)['message'], 'variable'),
    'Missing send parameters were queued instead of returning a useful error.');
$queued = $visit($a, 'POST', $sendPath, $sendData);
check($queued->getStatusCode() === 202 && $json($queued)['status'] === 'queued', 'Library send did not queue the approved message: '.$queued->getContent());
$repeat = $visit($a, 'POST', $sendPath, $sendData);
check($json($repeat)['id'] === $json($queued)['id'] && Illuminate\Support\Facades\DB::table('jobs')->count() === 1,
    'Repeated library send enqueued a duplicate.');
check($visit($b, 'POST', $sendPath, $sendData)->getStatusCode() === 404, 'Template send crossed the workspace boundary.');
Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
check($metaSend['template']['components'] === $sendComponents && $metaSend['template']['language']['code'] === 'en_US',
    'Database worker sent different component values or language.');

$longBody = str_repeat('Library preview benchmark sentence. ', 95);
App\Support\AccountContext::runFor($a->id, function () use ($longBody) {
    foreach (range(1, 31) as $index) {
        MessageTemplate::create(['name' => "large_library_{$index}", 'language' => 'en_US', 'category' => 'UTILITY',
            'status' => 'DRAFT', 'body_text' => $longBody, 'header_handle' => 'internal-fixture-handle']);
    }
});
$libraryUri = "{$path}?per_page=30&search=large_library";
$full = $visit($a, 'GET', $libraryUri);
$cards = $visit($a, 'GET', $libraryUri.'&view=card');
$cardData = $json($cards);
check($full->getStatusCode() === 200 && $cards->getStatusCode() === 200 && count($cardData['data']) === 30
    && $cardData['next_cursor'] && (int) $cardData['data'][0]['card_preview'] === 1
    && strlen($cardData['data'][0]['body_text']) === 512 && ! isset($cardData['data'][0]['header_handle']),
    'Card projection lost pagination or exposed internal media handles.');
check($json($visit($a, 'GET', $path.'/'.$cardData['data'][0]['id']))['body_text'] === $longBody,
    'Full template detail was truncated by the card projection.');
echo 'Template list response size for 30 long fixtures: '.strlen($full->getContent()).' full bytes, '.strlen($cards->getContent())." projected bytes.\n";

config(['services.whatsapp.app_id' => '4321']);
$mediaRequests = [];
Http::fake(function (Request $request) use (&$mediaRequests) {
    if (str_contains($request->url(), '/4321/uploads?')) {
        $mediaRequests[] = 'start';
        check(str_contains($request->url(), 'file_type=image%2Fpng'), 'Approval upload did not send the validated MIME type.');
        return Http::response(['id' => 'upload:dGVzdA==?sig=mock_signature']);
    }
    if (str_contains($request->url(), '/upload:dGVzdA==?sig=mock_signature')) {
        $mediaRequests[] = 'upload';
        check($request->hasHeader('file_offset', '0') && $request->hasHeader('Authorization', 'OAuth fixture-only'), 'Incorrect resumable upload headers.');
        return Http::response(['h' => '4::mock_approval_handle']);
    }
    return null;
});
$sampleFile = Illuminate\Http\UploadedFile::fake()->image('approval.png', 5, 5);
$handle = $app->make(MetaCloudApiService::class)->uploadTemplateHeader($senderA, $sampleFile);
check($handle === '4::mock_approval_handle' && $mediaRequests === ['start', 'upload'], 'Resumable approval upload failed.');

echo "Template approval and lifecycle smoke passed.\n";

