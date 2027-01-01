<?php

namespace App\Actions;

use App\Data\LocalFile;
use App\Http\Integrations\Arr\Requests\GetMetadata;
use App\Models\ArrConnection;
use App\Models\Episode;
use App\Models\MediaFile;
use App\Models\Upload;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;

final readonly class WriteUploadMetadata
{
    private const int FORMAT_VERSION = 1;

    public function handle(Upload $upload, LocalFile $video): ?LocalFile
    {
        $mediaFile = $upload->mediaFile()->with(['arrConnection', 'movie', 'episodes.series'])->first();

        if ($mediaFile === null) {
            return null;
        }

        try {
            $details = $this->details($mediaFile);
        } catch (FatalRequestException|RequestException $exception) {
            Log::warning("Could not get the metadata of {$upload->fileName()}: {$exception->getMessage()}", ['path' => $upload->path]);

            return null;
        }

        if ($details === null) {
            return null;
        }

        $path = sys_get_temp_dir().'/cidarr-metadata-'.Str::uuid()->toString().'.json';

        File::put($path, collect(['version' => self::FORMAT_VERSION, ...$details, ...$this->tracks($mediaFile)])
            ->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        touch($path, $video->modifiedAt);

        return LocalFile::at($path);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function details(MediaFile $mediaFile): ?array
    {
        $connection = $mediaFile->arrConnection;

        if ($connection !== null && $mediaFile->movie !== null) {
            return [
                'type' => 'movie',
                'movie' => $this->metadata($connection, 'movie', $mediaFile->movie->arr_id),
            ];
        }

        $episodes = $mediaFile->episodes->sortBy([['season_number', 'asc'], ['episode_number', 'asc']]);
        $series = $episodes->first()?->series;

        if ($connection === null || $series === null) {
            return null;
        }

        return [
            'type' => 'episode',
            'series' => $this->seriesMetadata($connection, $series->arr_id, $episodes->pluck('season_number')),
            'episodes' => $episodes
                ->map(fn (Episode $episode): array => $this->metadata($connection, 'episode', $episode->arr_id))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, int>  $seasonNumbers
     * @return array<string, mixed>
     */
    private function seriesMetadata(ArrConnection $connection, int $id, Collection $seasonNumbers): array
    {
        $metadata = new Fluent($this->metadata($connection, 'series', $id));
        $seasons = $metadata->collect('seasons')->whereIn('seasonNumber', $seasonNumbers)->values()->all();

        return collect($metadata->toArray())->except('seasons')->when($seasons !== [], fn (Collection $values): Collection => $values->put('seasons', $seasons))->all();
    }

    /**
     * @param  'movie'|'series'|'episode'  $type
     * @return array<string, mixed>
     */
    private function metadata(ArrConnection $connection, string $type, int $id): array
    {
        return $connection->connector()->send(new GetMetadata($connection->api_version ?? 'v3', $type, $id))->dto()->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function tracks(MediaFile $mediaFile): array
    {
        $info = new Fluent($mediaFile->media_info ?? []);

        return [
            'duration' => $info->get('duration'),
            'video' => $this->pick($info->collect('video'), ['index', 'codec', 'profile', 'level', 'width', 'height', 'frameRate', 'bitDepth', 'dynamicRange', 'bitRate']),
            'audio' => $this->pick($info->collect('audio'), ['index', 'codec', 'profile', 'channels', 'channelLayout', 'sampleRate', 'bitRate', 'language', 'title', 'default']),
            'subtitles' => $this->pick($info->collect('subtitles'), ['index', 'codec', 'language', 'title', 'default', 'forced']),
        ];
    }

    /**
     * @param  Collection<array-key, mixed>  $tracks
     * @param  array<int, string>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function pick(Collection $tracks, array $fields): array
    {
        return $tracks->map(fn (array $track): array => collect($track)->only($fields)->all())->values()->all();
    }
}
