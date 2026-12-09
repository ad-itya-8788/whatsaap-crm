<?php

require __DIR__.'/super-admin-smoke.php';

use App\Jobs\ImportContacts;
use App\Support\ContactImportRows;
use App\Support\SpreadsheetExport;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$temporary = sys_get_temp_dir().'/crm-contact-import-test-'.bin2hex(random_bytes(8));
config(['filesystems.disks.local.root' => $temporary, 'queue.connections.database.connection' => 'sqlite']);
Storage::forgetDisk('local');
$disk = Storage::disk('local');
$disk->makeDirectory('contact-imports');
register_shutdown_function(fn () => (new Illuminate\Filesystem\Filesystem())->deleteDirectory($temporary));

$count = 10002;
$phones = static function () use ($count): Generator {
    for ($number = 0; $number < $count; $number++) {
        yield (string) (919990000000 + $number);
    }
};

SpreadsheetExport::save($disk->path('contact-imports/source.xlsx'), ['Contacts' => function ($write) use ($phones): void {
    $write(['phone']);
    foreach ($phones() as $phone) {
        $write([$phone]);
    }
}]);
$rows = 0;
foreach (ContactImportRows::readPath($disk->path('contact-imports/source.xlsx'), 'xlsx') as $number => $row) {
    check($number === ++$rows, 'Excel rows were lost or duplicated at a chunk boundary.');
    if ($number > 1) {
        check($row[0] === (string) (919990000000 + $number - 2), 'Excel changed a contact phone number.');
    }
}
check($rows === $count + 1, 'Excel reader stopped before the end of the upload.');

$source = 'contact-imports/contacts.csv';
$stream = fopen($disk->path($source), 'wb');
fwrite($stream, "phone\n");
foreach ($phones() as $phone) {
    fwrite($stream, $phone."\n");
}
fwrite($stream, "919990000000\ninvalid\n");
fclose($stream);

$id = (string) Str::uuid();
DB::table('contact_imports')->insert([
    'id' => $id, 'owner_id' => $ownerA->id, 'requested_by' => $ownerA->id,
    'file_path' => $source, 'file_extension' => 'csv', 'dry_run' => false,
    'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
]);
ImportContacts::dispatch($id)->onConnection('database');
$start = hrtime(true);
Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
$import = DB::table('contact_imports')->find($id);
check($import->status === 'completed' && $import->total === $count + 2 && $import->imported === $count && $import->skipped === 2,
    'Contact worker did not process the full CSV.');
check(DB::table('contacts')->where('owner_id', $ownerA->id)->where('phone_normalized', 'like', '919990%')->count() === $count,
    'Expected all unique contacts in the importing workspace.');
check(DB::table('contacts')->where('owner_id', $ownerB->id)->where('phone_normalized', 'like', '919990%')->doesntExist(),
    'Contacts were written to the other workspace.');
check(!$disk->exists($source), 'Successful import did not delete the uploaded file.');
printf("Read %d Excel contacts and imported %d CSV contacts through the database queue in %.2fs. Two invalid or duplicate rows skipped.\n",
    $rows - 1, $import->imported, (hrtime(true) - $start) / 1e9);
