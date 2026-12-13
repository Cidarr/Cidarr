<?php

namespace App\Actions;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

final readonly class RestoreBackup
{
    public function handle(string $zipPath): void
    {
        if (! File::isFile($zipPath)) {
            throw new RuntimeException('Backup file not found.');
        }

        $tempDir = sys_get_temp_dir().'/cidarr-restore-'.Str::uuid();
        File::ensureDirectoryExists($tempDir);

        try {
            $stagedDb = $tempDir.'/database.sqlite';
            $rollbackDb = $tempDir.'/rollback.sqlite';

            $appKey = $this->extractArchive($zipPath, $tempDir);
            $this->assertValidDatabase($stagedDb);

            $this->applyRestore($stagedDb, $rollbackDb, $appKey);

            Log::info('Restored Cidarr backup.');
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    private function extractArchive(string $zipPath, string $extractTo): string
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The backup file is not a valid ZIP archive.');
        }

        try {
            if ($zip->locateName('database.sqlite') === false || $zip->locateName('app.key') === false) {
                throw new RuntimeException('The backup archive must contain both database.sqlite and app.key.');
            }

            $appKey = trim((string) $zip->getFromName('app.key'));

            if (strlen($appKey) < 16) {
                throw new RuntimeException('The backup archive contains an invalid app.key.');
            }

            if (! $zip->extractTo($extractTo, 'database.sqlite')) {
                throw new RuntimeException('Could not extract database.sqlite from the backup archive.');
            }

            return $appKey;
        } finally {
            $zip->close();
        }
    }

    private function assertValidDatabase(string $path): void
    {
        if (! File::isFile($path) || File::size($path) < 16) {
            throw new RuntimeException('The backup archive does not contain a valid SQLite database.');
        }

        try {
            $pdo = new PDO('sqlite:'.$path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $statement = $pdo->query('PRAGMA quick_check');

            if ($statement === false || $statement->fetchColumn() !== 'ok') {
                throw new RuntimeException('The backup archive does not contain a valid SQLite database.');
            }
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('The backup archive does not contain a valid SQLite database.');
        }
    }

    private function applyRestore(string $stagedDb, string $rollbackDb, string $appKey): void
    {
        $configFolder = Str::rtrim((string) config('cidarr.config_folder'), '/');
        File::ensureDirectoryExists($configFolder);

        $targetDb = $this->targetDatabasePath($configFolder);
        $targetKey = $configFolder.'/app.key';
        $hadExistingDb = File::isFile($targetDb);
        $previousKey = File::isFile($targetKey) ? File::get($targetKey) : null;
        $previousConfigKey = (string) config('app.key');

        if ($hadExistingDb) {
            $this->snapshotDatabase($targetDb, $rollbackDb);
        }

        $this->disconnectFileDatabase();

        try {
            $this->writeDatabase($stagedDb, $targetDb, $hadExistingDb);
            File::put($targetKey, $appKey);
            $this->reloadApplication($appKey);
        } catch (Throwable $exception) {
            $this->rollback($targetDb, $rollbackDb, $hadExistingDb, $targetKey, $previousKey, $previousConfigKey);

            throw new RuntimeException("Could not restore backup: {$exception->getMessage()}", 0, $exception);
        }
    }

    private function reloadApplication(string $appKey): void
    {
        config(['app.key' => $appKey]);

        if (app()->configurationIsCached()) {
            Artisan::call('config:clear');
        }

        if ($this->isFileDatabase()) {
            DB::purge('sqlite');
            Artisan::call('migrate', ['--force' => true]);
        }
    }

    private function snapshotDatabase(string $sourcePath, string $snapshotPath): void
    {
        $pdo = new PDO('sqlite:'.$sourcePath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->prepare('VACUUM INTO ?')->execute([$snapshotPath]);
    }

    private function writeDatabase(string $sourcePath, string $targetPath, bool $targetExists): void
    {
        if (! $targetExists) {
            File::copy($sourcePath, $targetPath);

            return;
        }

        // SQLite's online backup API (.restore) overwrites pages in-place on the existing inode so
        // concurrent WAL readers (php-fpm, queue worker, encoder daemon) do not hold stale locks.
        $escapedSource = Str::replace(['\\', '"'], ['\\\\', '\\"'], $sourcePath);
        $result = Process::timeout(60)->run([
            'sqlite3',
            '-bail',
            $targetPath,
            '.timeout 10000',
            ".restore \"{$escapedSource}\"",
            'PRAGMA journal_mode=WAL;',
        ]);

        if ($result->failed()) {
            $detail = trim($result->errorOutput() ?: $result->output());

            throw new RuntimeException($detail !== '' ? $detail : 'sqlite3 restore failed.');
        }
    }

    private function rollback(
        string $targetDb,
        string $rollbackDb,
        bool $hadExistingDb,
        string $targetKey,
        ?string $previousKey,
        string $previousConfigKey,
    ): void {
        try {
            if ($hadExistingDb && File::isFile($rollbackDb)) {
                $this->writeDatabase($rollbackDb, $targetDb, File::isFile($targetDb));
            } elseif (! $hadExistingDb) {
                File::delete($targetDb);
            }

            if ($previousKey !== null) {
                File::put($targetKey, $previousKey);
            }

            config(['app.key' => $previousConfigKey]);
            $this->disconnectFileDatabase();
        } catch (Throwable $rollbackException) {
            Log::error('Failed to roll back Cidarr backup restore.', [
                'error' => $rollbackException->getMessage(),
            ]);
        }
    }

    private function isFileDatabase(): bool
    {
        $configured = (string) config('database.connections.sqlite.database');

        return $configured !== '' && $configured !== ':memory:';
    }

    private function targetDatabasePath(string $configFolder): string
    {
        return $this->isFileDatabase()
            ? (string) config('database.connections.sqlite.database')
            : $configFolder.'/database.sqlite';
    }

    private function disconnectFileDatabase(): void
    {
        if ($this->isFileDatabase()) {
            DB::purge('sqlite');
        }
    }
}
