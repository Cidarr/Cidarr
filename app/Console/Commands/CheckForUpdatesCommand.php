<?php

namespace App\Console\Commands;

use App\Actions\CheckForUpdates;
use Illuminate\Console\Command;

class CheckForUpdatesCommand extends Command
{
    protected $signature = 'cidarr:check-updates';

    protected $description = 'Check GitHub Releases for newer versions of Cidarr';

    public function handle(CheckForUpdates $checkForUpdates): int
    {
        $releases = $checkForUpdates->refresh();
        $latest = $checkForUpdates->latestStable($releases);

        if ($latest === null) {
            $this->info('No releases found.');

            return self::SUCCESS;
        }

        $this->info("Latest release: {$latest->version} (installed: {$checkForUpdates->currentVersion()}).");

        return self::SUCCESS;
    }
}
