<?php

use App\Actions\CreateBackup;
use App\Actions\RestoreBackup;
use App\Data\BackupSettings;
use App\Enums\BackupType;
use App\Enums\ConversionStatus;
use App\Enums\ScheduledTask;
use App\Models\Conversion;
use App\Models\TaskRun;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    Storage::fake();
    Storage::makeDirectory('config');
    Storage::put('config/app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config(['cidarr.config_folder' => Storage::path('config')]);
});

test('creates a manual backup containing database.sqlite and app.key, lists it, downloads it, and deletes it', function () {
    $this->from(route('system.backup'))
        ->post(route('system.backup.store'))
        ->assertRedirect(route('system.backup'))
        ->assertInertiaFlash('toast.type', 'success');

    $files = Storage::files('config/backups/manual');
    expect($files)->toHaveCount(1);

    $filename = basename($files[0]);

    $zip = new ZipArchive;
    expect($zip->open(Storage::path($files[0])))->toBeTrue()
        ->and($zip->getFromName('app.key'))->toBe(Storage::get('config/app.key'));

    $dbBytes = (string) $zip->getFromName('database.sqlite');
    $zip->close();

    expect($dbBytes)->toStartWith("SQLite format 3\0");

    $this->get(route('system.backup'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/Backup')
            ->has('backups', 1)
            ->where('backups.0.type', 'manual')
            ->where('backups.0.filename', $filename),
        );

    $this->get(route('system.backup.download', ['type' => 'manual', 'filename' => $filename]))
        ->assertOk()
        ->assertDownload($filename)
        ->assertHeader('content-type', 'application/zip');

    $this->from(route('system.backup'))
        ->delete(route('system.backup.destroy', ['type' => 'manual', 'filename' => $filename]))
        ->assertRedirect(route('system.backup'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(Storage::files('config/backups/manual'))->toBeEmpty();
});

test('rejects invalid backup types and path traversal filenames', function () {
    $this->get('/system/backup/invalid/file.zip')->assertNotFound();
    $this->get('/system/backup/manual/..%2Fapp.key')->assertNotFound();
    $this->delete('/system/backup/manual/missing.zip')->assertNotFound();
    $this->post('/system/backup/manual/missing.zip/restore')->assertNotFound();
});

test('scheduled backup respects interval and prunes expired scheduled backups while keeping manual backups', function () {
    new BackupSettings(intervalDays: 3, retentionDays: 10)->save();

    $manual = app(CreateBackup::class)->handle(BackupType::Manual);
    touch(Storage::path("config/backups/manual/{$manual->filename}"), now()->subDays(60)->timestamp);

    Storage::put('config/backups/scheduled/cidarr_backup_v3.0.0_2026.01.01_00.00.00.zip', 'expired');
    touch(Storage::path('config/backups/scheduled/cidarr_backup_v3.0.0_2026.01.01_00.00.00.zip'), now()->subDays(20)->timestamp);

    $this->artisan('cidarr:run-task backup --scheduled')->assertSuccessful();

    expect(TaskRun::query()->sole()->task)->toBe(ScheduledTask::Backup)
        ->and(Storage::files('config/backups/scheduled'))->toHaveCount(1)
        ->and(Storage::exists('config/backups/scheduled/cidarr_backup_v3.0.0_2026.01.01_00.00.00.zip'))->toBeFalse()
        ->and(Storage::exists("config/backups/manual/{$manual->filename}"))->toBeTrue();

    $this->artisan('cidarr:backup --scheduled')
        ->expectsOutput('Scheduled backup is not due yet.')
        ->assertSuccessful();

    expect(Storage::files('config/backups/scheduled'))->toHaveCount(1);
});

test('restores from an existing backup and from an uploaded archive', function () {
    $originalKey = 'base64:'.base64_encode(str_repeat('a', 32));
    Storage::put('config/app.key', $originalKey);

    $backup = app(CreateBackup::class)->handle(BackupType::Manual);

    $newKey = 'base64:'.base64_encode(str_repeat('z', 32));
    Storage::put('config/app.key', $newKey);

    $this->from(route('system.backup'))
        ->post(route('system.backup.restore', ['type' => 'manual', 'filename' => $backup->filename]))
        ->assertRedirect(route('system.backup'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(Storage::get('config/app.key'))->toBe($originalKey)
        ->and(Storage::exists('config/database.sqlite'))->toBeTrue();

    Storage::put('config/app.key', $newKey);

    $upload = new UploadedFile(
        Storage::path("config/backups/manual/{$backup->filename}"),
        $backup->filename,
        'application/zip',
        test: true,
    );

    $this->from(route('system.backup'))
        ->post(route('system.backup.restore-upload'), ['backup' => $upload])
        ->assertRedirect(route('system.backup'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(Storage::get('config/app.key'))->toBe($originalKey);
});

test('rejects invalid backup archives without overwriting current config', function () {
    $currentKey = Storage::get('config/app.key');
    $badZipPath = Storage::path('config/bad.zip');

    $zip = new ZipArchive;
    $zip->open($badZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('database.sqlite', 'not a sqlite file');
    $zip->addFromString('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    $zip->close();

    $upload = new UploadedFile($badZipPath, 'bad.zip', 'application/zip', test: true);

    $this->from(route('system.backup'))
        ->post(route('system.backup.restore-upload'), ['backup' => $upload])
        ->assertRedirect(route('system.backup'))
        ->assertInertiaFlash('toast.type', 'error');

    expect(Storage::get('config/app.key'))->toBe($currentKey);
});

test('snapshots a real file-backed sqlite database with its rows intact', function () {
    $dbPath = Storage::path('config/database.sqlite');
    $pdo = new PDO('sqlite:'.$dbPath);
    $pdo->exec('CREATE TABLE sample (val TEXT)');
    $pdo->exec("INSERT INTO sample (val) VALUES ('before-backup')");
    unset($pdo);

    $originalDatabase = config('database.connections.sqlite.database');
    config(['database.connections.sqlite.database' => $dbPath]);

    try {
        $backup = app(CreateBackup::class)->handle(BackupType::Manual);
    } finally {
        config(['database.connections.sqlite.database' => $originalDatabase]);
    }

    $zip = new ZipArchive;
    $zip->open(Storage::path("config/backups/manual/{$backup->filename}"));
    $extracted = Storage::path('config/extracted.sqlite');
    file_put_contents($extracted, (string) $zip->getFromName('database.sqlite'));
    $zip->close();

    $checkPdo = new PDO('sqlite:'.$extracted);

    expect($checkPdo->query('SELECT val FROM sample')->fetchColumn())->toBe('before-backup');
});

test('restores a live WAL sqlite database in-place while another connection remains open', function () {
    $dbPath = Storage::path('config/database.sqlite');
    $openPdo = new PDO('sqlite:'.$dbPath);
    $openPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $openPdo->exec('PRAGMA journal_mode = WAL');
    $openPdo->exec('CREATE TABLE sample (val TEXT)');
    $openPdo->exec("INSERT INTO sample (val) VALUES ('before-backup')");

    $originalInode = fileinode($dbPath);

    $originalDatabase = config('database.connections.sqlite.database');
    config(['database.connections.sqlite.database' => $dbPath]);

    try {
        $backup = app(CreateBackup::class)->handle(BackupType::Manual);

        $openPdo->exec("UPDATE sample SET val = 'after-mutation'");
        expect($openPdo->query('SELECT val FROM sample')->fetchColumn())->toBe('after-mutation');

        config(['database.connections.sqlite.database' => $originalDatabase]);
        app(RestoreBackup::class)->handle(Storage::path("config/backups/manual/{$backup->filename}"));
    } finally {
        config(['database.connections.sqlite.database' => $originalDatabase]);
    }

    expect(fileinode($dbPath))->toBe($originalInode)
        ->and($openPdo->query('SELECT val FROM sample')->fetchColumn())->toBe('before-backup')
        ->and($openPdo->query('PRAGMA journal_mode')->fetchColumn())->toBe('wal');

    $openPdo->exec("INSERT INTO sample (val) VALUES ('post-restore-write')");
    expect((int) $openPdo->query('SELECT COUNT(*) FROM sample')->fetchColumn())->toBe(2);
});

test('passes activeQueueCount to the backup page so restore warnings reflect active conversions', function () {
    Conversion::factory()->converting()->create();
    Conversion::factory()->create(['status' => ConversionStatus::Queued]);
    Conversion::factory()->create(['status' => ConversionStatus::Done]);

    $this->get(route('system.backup'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('system/Backup')
            ->where('activeQueueCount', 2),
        );
});
