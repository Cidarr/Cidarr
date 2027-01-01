<?php

namespace App\Jobs;

use App\Actions\SyncStorage;
use App\Models\ServiceConnection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QueueIncompleteUploadsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $serviceConnectionId) {}

    public function handle(SyncStorage $syncStorage): void
    {
        $connection = ServiceConnection::query()->find($this->serviceConnectionId);

        if ($connection !== null) {
            $syncStorage->queueIncompleteUploads($connection);
        }
    }
}
