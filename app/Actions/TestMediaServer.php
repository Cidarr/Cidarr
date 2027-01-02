<?php

namespace App\Actions;

use App\Data\MediaServerLibraryFolder;
use App\Data\MediaServerSettings;
use App\Enums\ServiceConnectionType;
use App\Models\ArrConnection;
use App\Support\MediaServer;
use Illuminate\Support\Collection;

final readonly class TestMediaServer
{
    public function __construct(private MapArrPath $mapArrPath) {}

    public function handle(ServiceConnectionType $type, MediaServerSettings $settings): ?string
    {
        $label = $type->label();
        $libraryFolders = new MediaServer($type, $settings)->libraryFolders();

        if ($libraryFolders->isEmpty()) {
            return "{$label} has no libraries yet. Add your media folders in {$label} first.";
        }

        $missing = $this->rootFolders()
            ->map(fn (string $folder): string => $settings->toServerPath($folder))
            ->reject(fn (string $folder): bool => $libraryFolders->contains(
                fn (MediaServerLibraryFolder $library): bool => $library->contains($folder) || MapArrPath::isWithin($library->path, $folder),
            ));

        if ($missing->isEmpty()) {
            return null;
        }

        return "{$label} has no library for {$missing->join(', ', ' and ')}. Its library folders are {$libraryFolders->pluck('path')->unique()->join(', ', ' and ')}. Use Map Paths if these are the same files.";
    }

    /**
     * @return Collection<int, string>
     */
    private function rootFolders(): Collection
    {
        return ArrConnection::query()
            ->with('pathMappings')
            ->where('enabled', true)
            ->get()
            ->flatMap(fn (ArrConnection $connection): Collection => $connection->movies()->distinct()->pluck('root_folder_path')
                ->concat($connection->series()->distinct()->pluck('root_folder_path'))
                ->filter()
                ->map(fn (string $folder): string => MapArrPath::normalize($this->mapArrPath->toLocal($connection, $folder))))
            ->unique()
            ->sort()
            ->values();
    }
}
