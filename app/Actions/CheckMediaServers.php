<?php

namespace App\Actions;

use App\Enums\ServiceConnectionType;
use App\Exceptions\ServiceConnectionFailed;
use App\Models\ServiceConnection;
use App\Support\PlexAccount;

final readonly class CheckMediaServers
{
    public function __construct(private PlexAccount $plexAccount = new PlexAccount) {}

    public function handle(): void
    {
        ServiceConnection::query()
            ->mediaServers()
            ->where('enabled', true)
            ->get()
            ->each(fn (ServiceConnection $connection) => $this->check($connection));
    }

    private function check(ServiceConnection $connection): void
    {
        try {
            $connection->mediaServer()->libraryFolders();
        } catch (ServiceConnectionFailed $exception) {
            $connection->update(['error' => $exception->getMessage()]);

            return;
        }

        $connection->forgetFailure();

        if ($connection->type === ServiceConnectionType::Plex) {
            $this->plexAccount->keepTokenAlive($connection->mediaServerSettings()->apiKey);
        }
    }
}
