<?php

namespace App\Actions;

use App\Data\AudioStream;
use App\Data\MediaInfo;
use App\Data\PlaybackProfile;
use App\Data\SubtitleStream;
use App\Data\VideoStream;
use App\Enums\MediaFileStatus;
use App\Exceptions\ProbeFailed;
use App\Models\MediaFile;
use App\Models\Profile;
use Illuminate\Support\Facades\File;

final readonly class AnalyseLibraryFile
{
    public function __construct(
        private AnalyseMediaFile $analyseMediaFile,
        private CheckPlaybackCompatibility $checkPlaybackCompatibility,
        private BuildFfmpegCommand $buildFfmpegCommand,
        private ResolveMediaProfile $resolveMediaProfile,
    ) {}

    public function handle(MediaFile $mediaFile, bool $force = false): MediaFile
    {
        clearstatcache(true, $mediaFile->path);

        if (! File::isFile($mediaFile->path)) {
            $mediaFile->loadMissing('arrConnection');
            $connection = $mediaFile->arrConnection;
            $connectionName = $connection !== null ? $connection->name : 'The connected arr';
            $settingsSection = $connection !== null ? "Settings → {$connection->type->label()}" : 'Settings';

            $error = $mediaFile->path === $mediaFile->arr_path
                ? "{$connectionName} reported {$mediaFile->arr_path}, but that path does not exist or is not accessible by Cidarr. If {$connectionName} sees your media at a different path than Cidarr, add a Remote Path Mapping in {$settingsSection}."
                : "{$connectionName} reported {$mediaFile->arr_path}, which your Remote Path Mappings turn into {$mediaFile->path}, but that path does not exist or is not accessible by Cidarr. Check the Remote Path Mappings in {$settingsSection} and Cidarr's volume settings.";

            $mediaFile->update([
                'status' => MediaFileStatus::Missing,
                'file_size' => null,
                'file_mtime' => null,
                'planned_steps' => null,
                'error' => $error,
                'analysed_at' => now(),
            ]);

            return $mediaFile;
        }

        $fileSize = File::size($mediaFile->path);
        $fileMtime = File::lastModified($mediaFile->path);
        $resolved = $this->resolveMediaProfile->forMediaFile($mediaFile);

        if (
            ! $force
            && $mediaFile->analysed_at !== null
            && in_array($mediaFile->status, [MediaFileStatus::MatchesProfile, MediaFileStatus::NeedsWork], true)
            && $mediaFile->file_size === $fileSize
            && $mediaFile->file_mtime === $fileMtime
            && $mediaFile->profile_id === $resolved->profile?->id
            && $mediaFile->profile_rules_hash === $resolved->profile?->rules_hash
        ) {
            return $mediaFile;
        }

        try {
            $info = $this->analyseMediaFile->handle($mediaFile->path);
        } catch (ProbeFailed $exception) {
            $mediaFile->update([
                'status' => MediaFileStatus::Error,
                'file_size' => $fileSize,
                'file_mtime' => $fileMtime,
                'planned_steps' => null,
                'error' => $exception->getMessage(),
                'analysed_at' => now(),
            ]);

            return $mediaFile;
        }

        return $this->recordAnalysis($mediaFile, $info, $resolved->playback, $fileSize, $fileMtime, $resolved->profile);
    }

    public function recordAnalysis(
        MediaFile $mediaFile,
        MediaInfo $info,
        PlaybackProfile $profile,
        ?int $fileSize = null,
        ?int $fileMtime = null,
        ?Profile $profileModel = null,
    ): MediaFile {
        $report = $this->checkPlaybackCompatibility->handle($info, $profile);
        $playsEverywhere = $report->playsEverywhere();

        $plannedSteps = [];

        if (! $playsEverywhere && $info->primaryVideo() !== null) {
            $replacement = ReplaceOriginal::replacementPathFor($mediaFile->path, $profile->container);
            $plannedSteps = $this->buildFfmpegCommand
                ->handle($info, $profile, $mediaFile->path, $replacement)
                ->steps
                ->all();
        }

        $mediaFile->update([
            'status' => $playsEverywhere ? MediaFileStatus::MatchesProfile : MediaFileStatus::NeedsWork,
            'profile_id' => $profileModel?->id,
            'profile_rules_hash' => $profileModel?->rules_hash,
            'file_size' => $fileSize,
            'file_mtime' => $fileMtime,
            'size' => $fileSize ?? $mediaFile->size,
            'media_info' => self::summarizeMediaInfo($info),
            'checks' => $report->checksAsArray(),
            'planned_steps' => $plannedSteps,
            'error' => null,
            'analysed_at' => now(),
        ]);

        return $mediaFile;
    }

    /**
     * @return array<string, mixed>
     */
    private static function summarizeMediaInfo(MediaInfo $info): array
    {
        return [
            'container' => $info->formats->first(),
            'duration' => $info->duration,
            'size' => $info->size,
            'bitRate' => $info->bitRate,
            'faststart' => $info->faststart,
            'video' => $info->videoStreams
                ->reject(fn (VideoStream $stream): bool => $stream->isCoverArt())
                ->values()
                ->map(fn (VideoStream $stream): array => [
                    'index' => $stream->index,
                    'codec' => $stream->codec,
                    'profile' => $stream->profile,
                    'level' => $stream->levelNumber(),
                    'width' => $stream->width,
                    'height' => $stream->height,
                    'frameRate' => $stream->frameRate?->value(),
                    'bitDepth' => $stream->bitDepth,
                    'chromaSubsampling' => $stream->chromaSubsampling->value,
                    'dynamicRange' => $stream->dynamicRange->value,
                    'interlaced' => $stream->fieldOrder->isInterlaced() || $stream->firstFrameInterlaced === true,
                    'referenceFrames' => $stream->referenceFrames,
                    'hasClosedCaptions' => $stream->hasClosedCaptions,
                    'bitRate' => $stream->bitRate,
                    'language' => $stream->language,
                    'title' => $stream->title,
                ])
                ->all(),
            'audio' => $info->audioStreams
                ->map(fn (AudioStream $stream): array => [
                    'index' => $stream->index,
                    'codec' => $stream->codec,
                    'profile' => $stream->profile,
                    'channels' => $stream->channels,
                    'channelLayout' => $stream->channelLayout,
                    'sampleRate' => $stream->sampleRate,
                    'bitRate' => $stream->bitRate,
                    'language' => $stream->language,
                    'title' => $stream->title,
                    'default' => $stream->disposition->default,
                    'comment' => $stream->disposition->comment,
                ])
                ->all(),
            'subtitles' => $info->subtitleStreams
                ->map(fn (SubtitleStream $stream): array => [
                    'index' => $stream->index,
                    'codec' => $stream->codec,
                    'language' => $stream->language,
                    'title' => $stream->title,
                    'default' => $stream->disposition->default,
                    'forced' => $stream->disposition->forced,
                    'text' => $stream->isText(),
                ])
                ->all(),
        ];
    }
}
