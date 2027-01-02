<?php

namespace App\Actions;

use App\Exceptions\ServiceConnectionFailed;
use App\Models\ServiceConnection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final readonly class UpdateMediaServers
{
    public function handle(string $path, ?string $previousPath = null): void
    {
        ServiceConnection::query()
            ->mediaServers()
            ->where('enabled', true)
            ->get()
            ->each(fn (ServiceConnection $connection) => $this->update($connection, $path, $previousPath));
    }

    private function update(ServiceConnection $connection, string $path, ?string $previousPath): void
    {
        $file = File::basename($path);

        try {
            $isInLibrary = $connection->mediaServer()->update($path, $previousPath);
        } catch (ServiceConnectionFailed $exception) {
            $connection->update(['error' => $exception->getMessage()]);
            Log::warning("Could not update {$file} in {$connection->name}: {$exception->getMessage()}", ['path' => $path]);

            return;
        }

        $connection->forgetFailure();

        Log::info($isInLibrary
            ? "Asked {$connection->name} to update {$file}."
            : "{$connection->name} has no library that contains {$file}, so it was not updated.", ['path' => $path]);
    }
}
