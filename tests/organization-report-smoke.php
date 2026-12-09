<?php

require __DIR__.'/super-admin-smoke.php';

use App\Services\SuperAdmin\OrganizationReportFiles;
use Illuminate\Support\Facades\Storage;

$downloadVisit = static function ($actor, string $url) use ($kernel) {
    \Illuminate\Support\Facades\Auth::guard('web')->setUser($actor);
    return $kernel->handle(\Illuminate\Http\Request::create($url, 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
};
$decode = static function ($response): array {
    check($response->isSuccessful(), 'Reporting request failed ('.$response->getStatusCode().'): '.$response->getContent());
    return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
};
$from = now()->subDays(29)->toDateString();
$to = now()->toDateString();
$stamp = now()->subDay()->toDateTimeString();
$range = compact('from', 'to');
$query = '?'.http_build_query($range);
$base = '/super-admin/reports';
$data = "$base/{$a->id}/data";
$anotherAdmin = $makeUser('AnotherAdmin', $adminRole);
$temp = sys_get_temp_dir().'/crm-report-test-'.bin2hex(random_bytes(8));
config(['filesystems.disks.local.root' => $temp, 'queue.connections.database.connection' => 'sqlite']);
Storage::forgetDisk('local');
register_shutdown_function(static function () use ($temp): void {
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($temp);
});

$seed = static function ($owner, string $name) use ($stamp): int {
    $contact = DB::table('contacts')->insertGetId(['owner_id' => $owner->id, 'name' => $name,
        'phone' => 'SECRET-PHONE', 'wa_user_id' => 'SECRET-WA-ID', 'created_at' => $stamp, 'updated_at' => $stamp]);
    return DB::table('conversations')->insertGetId(['owner_id' => $owner->id, 'contact_id' => $contact, 'created_at' => $stamp]);
};

$conversation = $seed($ownerA, 'SECRET-CONTACT');
$otherConversation = $seed($ownerB, 'SECRET-OTHER-WORKSPACE');
$fixture = [
    'conversation_id' => $conversation, 'owner_id' => $ownerA->id, 'sender_id' => $ownerA->id,
    'sender_type' => 'agent', 'content_type' => 'template', 'template_name' => '=1+1',
    'created_at' => $stamp, 'content_text' => 'SECRET-MESSAGE-BODY', 'status' => 'delivered',
];
$deliveryId = DB::table('messages')->insertGetId($fixture);
DB::table('messages')->insert([
    array_replace($fixture, ['status' => 'read']),
    array_replace($fixture, ['status' => 'pending']),
    array_replace($fixture, ['status' => 'failed']),
    array_replace($fixture, ['status' => 'sent', 'sender_id' => null, 'template_name' => null, 'sender_type' => 'customer']),
    array_replace($fixture, ['owner_id' => $ownerB->id, 'conversation_id' => $otherConversation,
        'sender_id' => $ownerB->id, 'template_name' => 'SECRET-OTHER-TEMPLATE']),
    array_replace($fixture, ['created_at' => now()->subDays(31)->toDateTimeString()]),
]);
DB::table('broadcasts')->insert(['owner_id' => $ownerA->id, 'name' => 'Campaign', 'audience' => '[]',
    'total' => 5, 'sent' => 4, 'delivered' => 3, 'read' => 1, 'failed' => 1, 'created_at' => $stamp]);
$reportKey = DB::table('api_keys')->insertGetId(['owner_id' => $ownerA->id, 'name' => 'Report fixture',
    'key_prefix' => 'secret-report', 'key_hash' => hash('sha256', 'REPORT-SECRET-KEY'), 'is_active' => true]);
$log = [
    'api_key_id' => $reportKey, 'owner_id' => $ownerA->id, 'application_name' => 'Private App',
    'enquiry_id' => 'one', 'enquiry_type' => 'test', 'phone' => 'SECRET-API-PHONE',
    'message_id' => $deliveryId, 'created_at' => $stamp, 'http_status' => 201, 'source' => 'message',
];
DB::table('enquiry_api_logs')->insert([
    $log, array_replace($log, ['enquiry_id' => 'two', 'http_status' => 422]),
    array_replace($log, ['enquiry_id' => 'test', 'source' => 'integration_test']),
    array_replace($log, ['enquiry_id' => 'campaign', 'source' => 'broadcast']),
]);

check($visit($ownerA, 'GET', $data.$query)->getStatusCode() === 403, 'Workspace owner accessed report data.');
check($visit($ownerA, 'POST', "$base/{$a->id}/exports", $range + ['format' => 'pdf'])->getStatusCode() === 403, 'Workspace owner started an export.');
check($visit($admin, 'GET', "$base/9999/data".$query)->getStatusCode() === 404, 'Nonexistent organization accepted.');
$search = $decode($visit($admin, 'GET', "$base/organizations?q=Alph"));
check(count($search) === 1 && $search[0]['id'] === $a->id, 'Organization search returned unexpected results.');
check($decode($visit($admin, 'GET', "$base/organizations?q=%25")) === [], 'Search incorrectly treated a wildcard as a match.');
foreach ([
    ['from' => $to, 'to' => $from], ['from' => 'not-a-date', 'to' => $to],
    ['from' => $from, 'to' => now()->addDay()->toDateString()], ['from' => '2000-01-01', 'to' => $to],
    $range + ['tab' => 'invalid'], $range + ['page' => '0'],
] as $invalid) {
    check($visit($admin, 'GET', $data.'?'.http_build_query($invalid))->getStatusCode() === 422, 'Invalid report filters accepted.');
}

$summary = $decode($visit($admin, 'GET', $data.$query.'&organization_id='.$b->id));
check(count($summary['trend']) === 30, 'Trend did not return every inclusive day.');
check($summary['organization']['id'] === $a->id && $summary['metrics']['messages'] === ['current' => 5, 'previous' => 1], 'Summary count or organization boundary failed.');
check($summary['metrics']['delivered']['current'] === 2 && $summary['metrics']['read']['current'] === 1
    && $summary['metrics']['delivery_rate']['current'] > 66.6 && $summary['read_rate'] === 33.3, 'Delivery and read KPIs are incorrect.');
check($summary['channels']['External API'] === 1, 'Multiple API rows double-counted one message.');
check($summary['api'] === ['successful' => 1, 'failed' => 1, 'unconfirmed' => 0], 'API source or outcome classification failed.');
$other = $decode($visit($admin, 'GET', "$base/{$b->id}/data".$query));
check($other['metrics']['messages']['current'] === 1 && $other['templates'][0]['template_name'] === 'SECRET-OTHER-TEMPLATE', 'Organization switch mixed report data.');
$empty = $decode($visit($admin, 'GET', $data.'?'.http_build_query(['from' => $to, 'to' => $to])));
check(count($empty['trend']) === 1 && $empty['metrics']['messages']['current'] === 0 && $empty['metrics']['delivery_rate']['current'] === null, 'Empty date range is inaccurate.');

$expectedCounts = ['messages' => 5, 'broadcasts' => 1, 'api' => 2, 'templates' => 1, 'contacts' => 1, 'team' => 1, 'errors' => 1];
foreach ($expectedCounts as $tab => $expected) {
    $records = $decode($visit($admin, 'GET', $data.$query.'&tab='.$tab));
    check($records['total'] === $expected, "Unexpected count for {$tab}.");
    check(!str_contains(json_encode($records), 'SECRET-'), "{$tab} exposed confidential fields.");
}

$makeExport = static fn (string $format) => $decode($visit($admin, 'POST', "$base/{$a->id}/exports", $range + compact('format')));
$files = app(OrganizationReportFiles::class);
$exportPath = static function (array $result) use ($files): string {
    $record = DB::table('organization_report_exports')->find($result['id']);
    return Storage::disk('local')->path($files->path($record));
};
$excel = $makeExport('xlsx');
check($excel['status'] === 'ready', 'Small XLSX did not complete synchronously. Check application logs.');
$zip = new ZipArchive();
check($zip->open($exportPath($excel)) === true, 'XLSX archive is unreadable.');
check($zip->locateName('xl/charts/chart3.xml') !== false && str_contains($zip->getFromName('xl/drawings/drawing1.xml'), 'pic'),
    'Excel charts or branded drawing are missing.');
check(simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml')) !== false, 'Worksheet XML is invalid.');
check($zip->locateName('xl/worksheets/sheet2.xml') === false, 'Extra worksheets were exported.');
check(str_contains($zip->getFromName('xl/charts/chart1.xml'), 'Overview!$R$2')
    && !str_contains($zip->getFromName('xl/sharedStrings.xml'), '=1+1'), 'Workbook included template entries or charts referenced an extra worksheet.');

check(!str_contains($zip->getFromName('xl/sharedStrings.xml'), 'SECRET-'), 'Spreadsheet includes confidential data.');
$zip->close();
foreach (array_chunk(array_fill(0, 10000, $fixture), 100) as $batch) {
    DB::table('messages')->insert($batch);
}

$measure = static function (callable $operation): array {
    $times = [];
    $queries = [];
    DB::enableQueryLog();
    try {
        for ($iteration = 0; $iteration < 7; $iteration++) {
            DB::flushQueryLog();
            $start = hrtime(true);
            $operation();
            $times[] = (hrtime(true) - $start) / 1e6;
            $queries[] = count(DB::getQueryLog());
        }
    } finally {
        DB::disableQueryLog();
    }
    sort($times);
    sort($queries);
    return [round($times[3], 2), $queries[3]];
};

$legacy = $measure(fn () => check($downloadVisit($admin, "$base?export=1&days=30&organization_id={$a->id}")->isSuccessful(), 'Legacy comparison request failed.'));
$cold = $measure(fn () => $decode($visit($admin, 'GET', $data.$query.'&refresh=1')));
$warm = $measure(fn () => $decode($visit($admin, 'GET', $data.$query)));
$records = $decode($visit($admin, 'GET', $data.$query.'&tab=messages&page=2'));
check($records['page'] === 2 && $records['total'] === 10005 && count($records['rows']) === 25, 'Server-side pagination did not use the correct scope.');

foreach (array_chunk(array_fill(0, 28894, ['owner_id' => $ownerA->id, 'created_at' => $stamp]), 300) as $batch) {
    DB::table('contacts')->insert($batch);
}
$decode($visit($admin, 'GET', $data.$query.'&refresh=1'));
DB::table('organization_report_exports')->where('id', $excel['id'])->update(['status' => 'queued', 'rows_total' => 28895]);
$started = hrtime(true);
$large = $makeExport('xlsx');
$exportSeconds = (hrtime(true) - $started) / 1e9;
check($large['id'] !== $excel['id'] && $large['status'] === 'ready' && $large['rows_total'] === 0, 'Overview reused a legacy detail job or queued an export.');
check(DB::table('jobs')->count() === 0, 'Summary export dispatched a job.');
$book = \PhpOffice\PhpSpreadsheet\IOFactory::load($exportPath($large));
check($book->getSheetNames() === ['Overview'], 'Unexpected sheets in overview workbook.');
check((int) $book->getSheet(0)->getCell('K9')->getValue() === 28895, 'Contact KPI did not include all contacts.');
check($book->getSheet(0)->getPageSetup()->getOrientation() === 'landscape'
    && $book->getSheet(0)->getPageSetup()->getPrintArea() === 'A1:P41', 'Workbook print layout did not fit the overview.');
check($book->getSheet(0)->getCell('I26')->getValue() === 'Outbound delivery summary'
    && $book->getSheet(0)->getStyle('K9')->getAlignment()->getHorizontal() === 'center', 'Workbook summary formatting is missing.');
$book->disconnectWorksheets();

$pdf = $makeExport('pdf');
check($pdf['status'] === 'ready', 'PDF did not complete synchronously. Check application logs.');
$pdfBytes = file_get_contents($exportPath($pdf));
check(str_starts_with($pdfBytes, '%PDF-') && preg_match_all('~/Type\s*/Page\b~', $pdfBytes) === 2, 'Expected a valid two-page summary PDF.');
$download = $downloadVisit($admin, $pdf['download_url']);
check($download->getStatusCode() === 200, 'Creator could not download (HTTP '.$download->getStatusCode().'): '.$download->getContent());
check($visit($anotherAdmin, 'GET', $pdf['download_url'])->getStatusCode() === 404, 'Another admin accessed a private export.');
check($visit($ownerA, 'GET', $pdf['download_url'])->getStatusCode() === 403, 'Workspace owner downloaded an export.');
$emptyPdf = $decode($visit($admin, 'POST', "$base/{$a->id}/exports", ['from' => $to, 'to' => $to, 'format' => 'pdf']));
check($emptyPdf['status'] === 'ready' && str_starts_with(file_get_contents($exportPath($emptyPdf)), '%PDF-'), 'An empty reporting period failed to produce a summary PDF.');

DB::table('organization_report_exports')->where('id', $pdf['id'])->update(['expires_at' => now()->subMinute()]);
check($visit($admin, 'GET', $pdf['download_url'])->getStatusCode() === 410, 'Expired file could still be downloaded.');
$files->cleanup();
check(!is_file($exportPath($pdf)) && DB::table('organization_report_exports')->find($pdf['id'])->status === 'expired', 'Cleanup did not remove the file and preserve the audit row.');

$workspaceVisit = static function ($user, array $params = []) use ($kernel, $range) {
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $headers = ['HTTP_ACCEPT' => 'application/json'];
    if ($user) {
        $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$user->createToken('workspace-report-test')->plainTextToken;
    }
    return $kernel->handle(\Illuminate\Http\Request::create('/api/app/reports/overview', 'GET',
        $range + $params, server: $headers));
};
$saveResponse = static function ($response, string $path): void {
    check($response->isSuccessful() && $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse,
        'Workspace report download failed (HTTP '.$response->getStatusCode().'): '.$response->getContent());
    ob_start();
    $response->sendContent();
    file_put_contents($path, ob_get_clean());
};
$permittedRole = \App\Models\Role::create(['name' => 'Reports viewer', 'slug' => 'reports-viewer',
    'is_active' => true, 'module_access' => ['reports']]);
$agent = $makeUser('ReportsAgent', $permittedRole);
$agent->forceFill(['owner_id' => $ownerA->id])->save();
$deniedRole = \App\Models\Role::create(['name' => 'Inbox only', 'slug' => 'inbox-only',
    'is_active' => true, 'module_access' => ['inbox']]);
$unpermitted = $makeUser('InboxOnly', $deniedRole);
$unpermitted->forceFill(['owner_id' => $ownerA->id])->save();
check($workspaceVisit(null, ['format' => 'pdf'])->getStatusCode() === 401, 'An anonymous visitor downloaded a workspace report.');
$denied = $workspaceVisit($unpermitted, ['format' => 'xlsx']);
check($denied->getStatusCode() === 403, 'A member without Reports permission returned HTTP '.$denied->getStatusCode().': '.$denied->getContent());
check($workspaceVisit($ownerA, ['format' => 'csv'])->getStatusCode() === 422, 'Invalid workspace format succeeded.');

$ownerOverview = $decode($workspaceVisit($ownerA, ['organization_id' => $b->id, 'owner_id' => $ownerB->id]));
check($ownerOverview['messages'] === 10005, 'The owner overview honored a different workspace ID.');
$agentOverview = $decode($workspaceVisit($agent));
check($agentOverview['messages'] === 0, 'Unassigned conversations leaked into the agent report.');
$path = Storage::disk('local')->path('workspace.xlsx');
$saveResponse($workspaceVisit($ownerA, ['format' => 'xlsx', 'organization_id' => $b->id]), $path);
$workspaceBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
check($workspaceBook->getSheetNames() === ['Overview'] && (int) $workspaceBook->getSheet(0)->getCell('A9')->getValue() === 10005,
    'Workspace overview workbook failed scope or summary checks.');
check(str_starts_with($workspaceBook->getSheet(0)->getCell('A4')->getValue(), 'Alpha'), 'The workbook showed the wrong organization name.');
$workspaceBook->disconnectWorksheets();
$saveResponse($workspaceVisit($agent, ['format' => 'xlsx']), $path);
$agentBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
check((int) $agentBook->getSheet(0)->getCell('A9')->getValue() === 0, 'Agent workbook included unassigned messages.');
$agentBook->disconnectWorksheets();
$path = Storage::disk('local')->path('workspace.pdf');
check($workspaceVisit($ownerB, ['format' => 'pdf'])->getStatusCode() === 401, 'An archived workspace could still export.');
$saveResponse($workspaceVisit($ownerA, ['format' => 'pdf', 'organization_id' => $b->id]), $path);
$workspacePdf = file_get_contents($path);
check(str_starts_with($workspacePdf, '%PDF-') && preg_match_all('~/Type\s*/Page\b~', $workspacePdf) === 1, 'Workspace PDF is not a one-page overview.');
echo "Workspace Reports authorization, owner and agent scope, Excel and PDF downloads passed.\n";

printf("Organization report smoke passed. Median SQLite HTTP requests (ms, queries): legacy [%s, %s], cold [%s, %s], warm [%s, %s]. Workbook summarized 28,895 contacts and 10,005 messages without a queue job in %.2fs.\n",
    ...[...$legacy, ...$cold, ...$warm, $exportSeconds]);
