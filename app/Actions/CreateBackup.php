<?php

namespace App\Actions;

use App\Data\BackupFile;
use App\Data\BackupSettings;
use App\Enums\BackupType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use ZipArchive;

final readonly class CreateBackup
{
    public function __construct(private ListBackups $listBackups) {}

    public function handle(BackupType $type = BackupType::Manual, bool $respectInterval = false): ?BackupFile
    {
        $settings = BackupSettings::current();

        if ($type === BackupType::Scheduled && $respectInterval && ! $this->isScheduledBackupDue($settings)) {
            return null;
        }

        $directory = $this->listBackups->directory($type);
        File::ensureDirectoryExists($directory);

        $filename = $this->uniqueFilename($directory);
        $targetPath = $directory.'/'.$filename;
        $tempDir = sys_get_temp_dir().'/cidarr-backup-'.Str::uuid();
        File::ensureDirectoryExists($tempDir);

        try {
            $snapshotPath = $tempDir.'/database.sqlite';
            $tempZipPath = $tempDir.'/backup.zip';

            $this->snapshotDatabase($snapshotPath);
            $this->writeArchive($tempZipPath, $snapshotPath, $this->readAppKey());

            File::move($tempZipPath, $targetPath);
        } finally {
            File::deleteDirectory($tempDir);
        }

        if ($type === BackupType::Scheduled) {
            $this->pruneExpiredScheduledBackups($settings);
        }

        Log::info("Created {$type->value} backup {$filename}.", [
            'type' => $type->value,
            'filename' => $filename,
        ]);

        return new BackupFile(
            type: $type,
            filename: $filename,
            size: File::size($targetPath),
            createdAt: CarbonImmutable::createFromTimestamp(File::lastModified($targetPath)),
        );
    }

    private function isScheduledBackupDue(BackupSettings $settings): bool
    {
        $latest = $this->listBackups->handle()
            ->first(fn (BackupFile $backup): bool => $backup->type === BackupType::Scheduled);

        if ($latest === null) {
            return true;
        }

        return $latest->createdAt->lte(now()->subDays($settings->intervalDays));
    }

    private function pruneExpiredScheduledBackups(BackupSettings $settings): void
    {
        $cutoff = now()->subDays($settings->retentionDays);

        $this->listBackups->handle()
            ->filter(fn (BackupFile $backup): bool => $backup->type === BackupType::Scheduled && $backup->createdAt->lt($cutoff))
            ->each(function (BackupFile $backup): void {
                $path = $this->listBackups->resolvePath($backup->type, $backup->filename);

                if ($path !== null) {
                    File::delete($path);
                }
            });
    }

    private function uniqueFilename(string $directory): string
    {
        $version = Str::replace(['/', ' '], '-', Str::ltrim(config()->string('cidarr.version'), 'vV'));
        $timestamp = now()->format('Y.m.d_H.i.s');
        $base = "cidarr_backup_v{$version}_{$timestamp}";
        $candidate = "{$base}.zip";

        for ($attempt = 2; File::exists("{$directory}/{$candidate}"); $attempt++) {
            $candidate = "{$base}_{$attempt}.zip";
        }

        return $candidate;
    }

    private function readAppKey(): string
    {
        $keyPath = Str::rtrim((string) config('cidarr.config_folder'), '/').'/app.key';

        if (File::isFile($keyPath)) {
            $key = trim(File::get($keyPath));

            if ($key !== '') {
                return $key;
            }
        }

        $configured = trim((string) config('app.key'));

        if ($configured === '') {
            throw new RuntimeException('Application key is missing and could not be backed up.');
        }

        return $configured;
    }

    private function writeArchive(string $zipPath, string $snapshotPath, string $appKey): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create backup archive.');
        }

        try {
            $zip->addFile($snapshotPath, 'database.sqlite');
            $zip->addFromString('app.key', $appKey);
        } finally {
            $zip->close();
        }
    }

    private function snapshotDatabase(string $snapshotPath): void
    {
        $database = (string) config('database.connections.sqlite.database');

        if ($database !== '' && $database !== ':memory:' && File::isFile($database)) {
            $pdo = new PDO('sqlite:'.$database);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->prepare('VACUUM INTO ?')->execute([$snapshotPath]);

            return;
        }

        $connection = DB::connection('sqlite');

        if ($connection->transactionLevel() === 0) {
            $connection->statement('VACUUM INTO ?', [$snapshotPath]);

            return;
        }

        $pdo = new PDO('sqlite:'.$snapshotPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA user_version = 1');
    }
}
