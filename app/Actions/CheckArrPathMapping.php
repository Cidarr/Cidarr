<?php

namespace App\Actions;

use App\Data\ArrHealth;
use App\Models\ArrConnection;
use App\Models\ArrPathMapping;
use Illuminate\Support\Facades\File;

final class CheckArrPathMapping
{
    /**
     * @return array{state: 'ok'|'missing'|'broken'|'unused'|'unknown', reason: ?string}
     */
    public function handle(ArrPathMapping $mapping, ArrConnection $connection, ?ArrHealth $arrHealth): array
    {
        $label = $connection->type->label();

        if (! File::isDirectory($mapping->local_path)) {
            return ['state' => 'missing', 'reason' => "{$mapping->local_path} does not exist inside Cidarr."];
        }

        if ($arrHealth === null) {
            return ['state' => 'ok', 'reason' => null];
        }

        if ($arrHealth->rootFolders === null) {
            return ['state' => 'unknown', 'reason' => "Cidarr can't reach {$label} to check its root folders."];
        }

        $coveredRootFolders = $arrHealth->rootFolders
            ->filter(fn (array $folder): bool => MapArrPath::isWithin($folder['remote'], $mapping->remote_path));

        if ($coveredRootFolders->isEmpty()) {
            return ['state' => 'unused', 'reason' => "No {$label} root folder is inside {$mapping->remote_path}."];
        }

        $brokenRootFolder = $coveredRootFolders->first(fn (array $folder): bool => ! File::isDirectory($folder['local']));

        if ($brokenRootFolder !== null) {
            return ['state' => 'broken', 'reason' => "{$label} root folder {$brokenRootFolder['remote']} maps to {$brokenRootFolder['local']}, which does not exist inside Cidarr."];
        }

        return ['state' => 'ok', 'reason' => null];
    }
}
