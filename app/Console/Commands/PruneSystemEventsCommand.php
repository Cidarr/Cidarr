<?php

namespace App\Console\Commands;

use App\Actions\PruneSystemEvents;
use Illuminate\Console\Command;

class PruneSystemEventsCommand extends Command
{
    protected $signature = 'cidarr:prune-events';

    protected $description = 'Prune old application events from the database';

    public function handle(PruneSystemEvents $pruneSystemEvents): int
    {
        $deleted = $pruneSystemEvents->handle();

        $this->info("Pruned {$deleted} old event(s).");

        return self::SUCCESS;
    }
}
