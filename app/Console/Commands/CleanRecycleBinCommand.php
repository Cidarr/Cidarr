<?php

namespace App\Console\Commands;

use App\Actions\CleanRecycleBin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CleanRecycleBinCommand extends Command
{
    protected $signature = 'cidarr:clean-recycle-bin';

    protected $description = 'Delete expired original files from Cidarr recycle bins';

    public function handle(CleanRecycleBin $cleanRecycleBin): int
    {
        $deleted = $cleanRecycleBin->handle();

        if ($deleted > 0) {
            Log::info('Cleaned up expired files from the recycle bin.', ['deleted' => $deleted]);
        }

        $this->info("Removed {$deleted} expired recycled file(s).");

        return self::SUCCESS;
    }
}
