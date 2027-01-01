<?php

namespace App\Actions;

use App\Data\LocalFile;
use App\Data\S3Settings;
use App\Models\ArrConnection;
use App\Models\Movie;
use App\Models\Series;
use App\Models\Upload;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final readonly class FindUploadFiles
{
    private const array SUBTITLE_EXTENSIONS = ['srt', 'ass', 'ssa', 'vtt'];

    public function __construct(private MapArrPath $mapArrPath) {}

    /**
     * @return Collection<string, LocalFile>
     */
    public function handle(Upload $upload, S3Settings $settings): Collection
    {
        $video = LocalFile::at($upload->path);

        if ($video === null) {
            return collect();
        }

        $videoKey = $this->keyFor($upload, $settings);

        return collect([$videoKey => $video])->union($settings->subtitles
            ? $this->subtitlesNextTo($upload->path)->mapWithKeys(fn (LocalFile $subtitle): array => [
                Str::replaceEnd(File::basename($upload->path), File::basename($subtitle->path), $videoKey) => $subtitle,
            ])
            : []);
    }

    public function keyFor(Upload $upload, S3Settings $settings): string
    {
        $rootFolder = $this->rootFolderOf($upload);

        if ($rootFolder === null && $upload->object_key !== null) {
            return Str::replaceEnd(File::basename($upload->object_key), File::basename($upload->path), $upload->object_key);
        }

        $path = $rootFolder !== null
            ? Str::after($upload->path, Str::finish($rootFolder, '/'))
            : File::basename(File::dirname($upload->path)).'/'.File::basename($upload->path);

        return collect([$settings->folder, $path])->filter()->join('/');
    }

    public function metadataKeyFor(Upload $upload, S3Settings $settings): string
    {
        return Str::replaceEnd(File::extension($upload->path), 'json', $this->keyFor($upload, $settings));
    }

    public function rootFolderOf(Upload $upload): ?string
    {
        if ($upload->arr_connection_id === null) {
            return null;
        }

        return $this->rootFoldersOf($upload->arr_connection_id)
            ->first(fn (string $folder): bool => MapArrPath::isWithin($upload->path, $folder));
    }

    /**
     * @return Collection<int, string>
     */
    private function rootFoldersOf(int $arrConnectionId): Collection
    {
        return once(function () use ($arrConnectionId): Collection {
            $connection = ArrConnection::query()->with('pathMappings')->findOrFail($arrConnectionId);

            return Movie::query()->where('arr_connection_id', $arrConnectionId)->distinct()->pluck('root_folder_path')
                ->concat(Series::query()->where('arr_connection_id', $arrConnectionId)->distinct()->pluck('root_folder_path'))
                ->filter()
                ->map(fn (string $folder): string => MapArrPath::normalize($this->mapArrPath->toLocal($connection, $folder)))
                ->sortByDesc(fn (string $folder): int => Str::length($folder))
                ->values();
        });
    }

    /**
     * @return Collection<int, LocalFile>
     */
    private function subtitlesNextTo(string $path): Collection
    {
        $stem = addcslashes(File::dirname($path).'/'.PlanExternalSubtitles::stemFor($path), '*?[]\\');

        return collect(self::SUBTITLE_EXTENSIONS)
            ->flatMap(fn (string $extension): array => [...File::glob("{$stem}.{$extension}"), ...File::glob("{$stem}.*.{$extension}")])
            ->map(fn (string $subtitle): ?LocalFile => LocalFile::at($subtitle))
            ->filter()
            ->values();
    }
}
