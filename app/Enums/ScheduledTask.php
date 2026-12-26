<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Cron\CronExpression;

enum ScheduledTask: string
{
    case SyncLibrary = 'sync_library';
    case ReanalyseLibrary = 'reanalyse_library';
    case CheckHealth = 'check_health';
    case CheckUpdates = 'check_updates';
    case Backup = 'backup';
    case CleanRecycleBin = 'clean_recycle_bin';
    case PruneEvents = 'prune_events';

    public function label(): string
    {
        return match ($this) {
            self::SyncLibrary => 'Sync Library',
            self::ReanalyseLibrary => 'Re-analyse Library',
            self::CheckHealth => 'Check Health',
            self::CheckUpdates => 'Application Update Check',
            self::Backup => 'Backup',
            self::CleanRecycleBin => 'Clean Up Recycle Bin',
            self::PruneEvents => 'Housekeeping',
        };
    }

    public function command(): string
    {
        return match ($this) {
            self::SyncLibrary => 'cidarr:sync-library',
            self::ReanalyseLibrary => 'cidarr:reanalyse-library',
            self::CheckHealth => 'cidarr:check-health',
            self::CheckUpdates => 'cidarr:check-updates',
            self::Backup => 'cidarr:backup --scheduled',
            self::CleanRecycleBin => 'cidarr:clean-recycle-bin',
            self::PruneEvents => 'cidarr:prune-events',
        };
    }

    public function cronExpression(): ?string
    {
        return match ($this) {
            self::SyncLibrary => '0 * * * *',
            self::ReanalyseLibrary => null,
            self::CheckHealth => '0 */6 * * *',
            self::CheckUpdates => '0 */6 * * *',
            self::Backup => '0 2 * * *',
            self::CleanRecycleBin => '0 0 * * *',
            self::PruneEvents => '0 0 * * *',
        };
    }

    public function intervalLabel(): string
    {
        return match ($this) {
            self::SyncLibrary => '1 hour',
            self::ReanalyseLibrary => 'Manual',
            self::CheckHealth => '6 hours',
            self::CheckUpdates => '6 hours',
            self::Backup => '1 day',
            self::CleanRecycleBin => '1 day',
            self::PruneEvents => '1 day',
        };
    }

    public function nextExecution(?CarbonImmutable $from = null): ?CarbonImmutable
    {
        $cron = $this->cronExpression();

        if ($cron === null) {
            return null;
        }

        $expression = new CronExpression($cron);
        $next = $expression->getNextRunDate(($from ?? CarbonImmutable::now())->setTimezone(config()->string('app.schedule_timezone'))->toDateTimeImmutable());

        return CarbonImmutable::instance($next);
    }
}
