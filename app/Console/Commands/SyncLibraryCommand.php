<?php

namespace App\Console\Commands;

use App\Actions\SyncArrLibrary;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cidarr:sync-library')]
#[Description('Sync movies, series, episodes, and media files from connected Radarr and Sonarr instances')]
class SyncLibraryCommand extends Command
{
    public function handle(SyncArrLibrary $syncArrLibrary): int
    {
        $summary = $syncArrLibrary->handle();

        $this->components->info(
            "Synced {$summary['connections']} connections: {$summary['movies']} movies, {$summary['series']} series, {$summary['episodes']} episodes, {$summary['queued_for_analysis']} queued for analysis.",
        );

        return self::SUCCESS;
    }
}
