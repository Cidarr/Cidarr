<?php

namespace App\Console\Commands;

use App\Actions\TestArrConnection;
use App\Data\ArrRootFolder;
use App\Exceptions\ArrConnectionFailed;
use App\Models\ArrConnection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cidarr:arr-test')]
#[Description('Test every Sonarr and Radarr connection and show what cidarr sees')]
class TestArrConnections extends Command
{
    public function handle(TestArrConnection $testArrConnection): int
    {
        $connections = ArrConnection::query()->where('enabled', true)->orderBy('type')->orderBy('name')->get();

        if ($connections->isEmpty()) {
            $this->components->warn('No enabled Sonarr or Radarr connections. Add them under Settings → Sonarr and Settings → Radarr.');

            return self::SUCCESS;
        }

        $failed = $connections->reject(function (ArrConnection $connection) use ($testArrConnection): bool {
            try {
                $check = $testArrConnection->handle($connection->type, $connection->url, $connection->api_key);
            } catch (ArrConnectionFailed $exception) {
                $this->components->twoColumnDetail("<options=bold>{$connection->name}</> <fg=gray>{$connection->url}</>", '<fg=red>FAILED</>');
                $this->line("  {$exception->getMessage()}");

                return false;
            }

            $this->components->twoColumnDetail(
                "<options=bold>{$connection->name}</> <fg=gray>{$connection->url}</>",
                "<fg=green>{$check->status->appName} {$check->status->version} · API {$check->apiVersion}</>",
            );

            $check->rootFolders->each(fn (ArrRootFolder $folder) => $this->line('  <fg=gray>Root folder</> '.$folder->path.($folder->accessible ? '' : ' <fg=yellow>(not accessible)</>')));

            return true;
        });

        return $failed->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
