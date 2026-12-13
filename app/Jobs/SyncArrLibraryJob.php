<?php

namespace App\Jobs;

use App\Actions\SyncArrLibrary;
use App\Models\ArrConnection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncArrLibraryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $arrConnectionId) {}

    public static function dispatchFor(ArrConnection $connection): void
    {
        $connection->update(['syncing_at' => now()]);
        self::dispatch($connection->id);
    }

    public function handle(SyncArrLibrary $syncArrLibrary): void
    {
        $connection = ArrConnection::query()->find($this->arrConnectionId);

        if ($connection === null || ! $connection->enabled) {
            ArrConnection::query()
                ->whereKey($this->arrConnectionId)
                ->update(['syncing_at' => null]);

            return;
        }

        $syncArrLibrary->syncConnection($connection);
    }

    public function failed(): void
    {
        ArrConnection::query()
            ->whereKey($this->arrConnectionId)
            ->update(['syncing_at' => null]);
    }
}
