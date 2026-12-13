<?php

namespace App\Console\Commands;

use App\Actions\CreateBackup;
use App\Enums\BackupType;
use Illuminate\Console\Command;

class CreateBackupCommand extends Command
{
    protected $signature = 'cidarr:backup {--scheduled : Create a scheduled backup if due}';

    protected $description = 'Create a backup archive of Cidarr database and application key';

    public function handle(CreateBackup $createBackup): int
    {
        $scheduled = (bool) $this->option('scheduled');
        $backup = $createBackup->handle(
            type: $scheduled ? BackupType::Scheduled : BackupType::Manual,
            respectInterval: $scheduled,
        );

        if ($backup === null) {
            $this->info('Scheduled backup is not due yet.');

            return self::SUCCESS;
        }

        $this->info("Created backup {$backup->filename}.");

        return self::SUCCESS;
    }
}
