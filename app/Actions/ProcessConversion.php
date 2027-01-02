<?php

namespace App\Actions;

use App\Data\CompatibilityReport;
use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\MediaManagementSettings;
use App\Data\PlaybackProfile;
use App\Enums\ConversionStatus;
use App\Enums\UploadTrigger;
use App\Exceptions\ConversionCancelled;
use App\Exceptions\ConversionFailed;
use App\Exceptions\ConversionInterrupted;
use App\Exceptions\ProbeFailed;
use App\Exceptions\ReplaceFailed;
use App\Models\Conversion;
use App\Models\MediaFile;
use App\Models\Profile;
use App\Support\CommandLine;
use App\Support\ConversionControl;
use App\Support\MediaDescription;
use App\Support\PhaseTimer;
use BackedEnum;
use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;

final readonly class ProcessConversion
{
    public const string RECYCLE_BIN_SETTING = 'recycle_bin';

    private const int PROGRESS_INTERVAL_SECONDS = 1;

    public function __construct(
        private AnalyseMediaFile $analyseMediaFile,
        private CheckPlaybackCompatibility $checkPlaybackCompatibility,
        private CheckFreeDiskSpace $checkFreeDiskSpace,
        private ConvertMediaFile $convertMediaFile,
        private ReplaceOriginal $replaceOriginal,
        private RescanArrItem $rescanArrItem,
        private AnalyseLibraryFile $analyseLibraryFile,
        private ResolveMediaProfile $resolveMediaProfile,
        private QueueUploads $queueUploads,
        private UpdateMediaServers $updateMediaServers,
    ) {}

    /**
     * @param  (Closure(): bool)|null  $isInterrupted
     * @param  (Closure((Closure(): void)|null): void)|null  $onStart
     */
    public function handle(Conversion $conversion, ?Closure $isInterrupted = null, ?Closure $onStart = null): void
    {
        $conversion = $conversion->fresh();

        if ($conversion?->status !== ConversionStatus::Queued) {
            return;
        }

        $path = $conversion->path;
        $mediaManagement = MediaManagementSettings::current();
        $useRecycleBin = $mediaManagement->recycleBin;
        $ffmpegOutput = null;

        try {
            $info = $this->analyseMediaFile->handle($path);
            $mediaFile = $this->resolveMediaFile($conversion, $path);
            $resolved = $mediaFile !== null
                ? $this->resolveMediaProfile->forMediaFile($mediaFile)
                : $this->resolveMediaProfile->resolve(null, null);
            $profile = $resolved->playback;
            $replacement = ReplaceOriginal::replacementPathFor($path, $profile->container);
            $report = $this->checkPlaybackCompatibility->handle($info, $profile);

            if ($report->playsEverywhere() && ! $conversion->force_reencode) {
                $this->finishIfQueued($conversion, ConversionStatus::Skipped, checks: $report);
                $this->syncSkippedMediaFile($conversion, $info, $profile, $path, $resolved->profile);
                Log::info("Skipped {$conversion->fileName()}: already matches its playback profile.", ['path' => $path]);

                if ($conversion->is_import) {
                    $this->queueUploads->forReadyFile($path, $conversion->arr_connection_id, $resolved->profile?->id, UploadTrigger::Import);
                }

                return;
            }

            if ($info->primaryVideo() === null) {
                $this->finishIfQueued($conversion, ConversionStatus::Failed, 'There is no video track to convert.', $report);

                return;
            }

            $this->replaceOriginal->recycleBinPathFor($path, $useRecycleBin, $profile->container);
            $command = $this->convertMediaFile->plan($info, $profile, $path, $replacement, $conversion->force_reencode);
            $this->checkFreeDiskSpace->handle(
                $path,
                $mediaManagement,
                copies: $profile->perSceneQuality ? 2 : 1,
                extraBytes: $command->isTwoPass() ? EncodeInTwoPasses::statisticsBytesFor($info, $profile) : 0,
            );

            if ($isInterrupted !== null && $isInterrupted()) {
                return;
            }

            $initialStatus = $profile->smartQuality && ! $profile->perSceneQuality && $command->reencodesVideo()
                ? ConversionStatus::Sampling
                : ConversionStatus::Converting;

            if (! $this->claimForConverting($conversion, $command, $report, $info->duration, $initialStatus)) {
                return;
            }

            $this->logPlan($info, $profile, $command);
            $control = new ConversionControl($conversion);
            $phases = new PhaseTimer($control);

            clearstatcache(true, $path);
            $sizeBefore = File::isFile($path) ? File::size($path) : null;

            $recycled = $this->convertMediaFile->replace(
                $info,
                $profile,
                $command,
                $path,
                useRecycleBin: $useRecycleBin,
                onProgress: $this->progressRecorder($conversion),
                onPhase: function (ConversionStatus $phase) use ($conversion, $isInterrupted, $onStart, $phases): void {
                    if ($onStart !== null) {
                        $onStart(null);
                    }

                    if ($this->cancelRequested($conversion)) {
                        throw new ConversionCancelled;
                    }

                    if ($isInterrupted !== null && $isInterrupted()) {
                        throw new ConversionInterrupted;
                    }

                    $conversion->update(['status' => $phase, 'phase_detail' => null]);
                    $phases->start($phase);
                },
                onStart: $onStart,
                settings: $mediaManagement,
                onOutput: static function (string $output) use (&$ffmpegOutput): void {
                    $ffmpegOutput = $output;
                },
                onPhaseDetail: function (string $detail) use ($conversion, $isInterrupted): void {
                    if ($this->cancelRequested($conversion)) {
                        throw new ConversionCancelled;
                    }

                    if ($isInterrupted !== null && $isInterrupted()) {
                        throw new ConversionInterrupted;
                    }

                    $conversion->update(['phase_detail' => $detail]);
                },
                onCommandUpdated: function (FfmpegCommand $updated) use ($conversion): void {
                    $conversion->update([
                        'steps' => $updated->steps->all(),
                        'command' => $this->formatCommand($updated),
                    ]);
                },
                control: $control,
            );
            $phases->stop();

            clearstatcache(true, $replacement);
            $sizeAfter = File::isFile($replacement) ? File::size($replacement) : null;

            $conversion->finish(ConversionStatus::Done, attributes: [
                'output_path' => $replacement,
                'recycled_path' => $recycled,
                'size_before' => $sizeBefore,
                'size_after' => $sizeAfter,
                'ffmpeg_output' => $ffmpegOutput,
            ]);

            $this->logOutcome($info, $sizeBefore, $sizeAfter, $phases);
            $this->syncConvertedMediaFile($conversion, $path, $replacement, $profile);
            $this->queueUploads->forConvertedFile($path, $replacement, $conversion->arr_connection_id, $resolved->profile?->id);

            Log::info("Converted {$conversion->fileName()}.", [
                'output_path' => $replacement,
                'recycled_path' => $recycled,
            ]);

            $this->rescanArrItem->handle($conversion);
            $this->updateMediaServers->handle($replacement, $path);
        } catch (ConversionCancelled) {
            EncodeScenes::forget($path);
            $conversion->finish(ConversionStatus::Cancelled);
            Log::info("Cancelled conversion of {$conversion->fileName()}.", ['path' => $path]);
        } catch (ConversionInterrupted) {
            $this->requeueAfterInterrupt($conversion);
        } catch (ConversionFailed|ReplaceFailed|ProbeFailed $exception) {
            if ($isInterrupted !== null && $isInterrupted() && $conversion->fresh()?->status !== ConversionStatus::Replacing) {
                $this->requeueAfterInterrupt($conversion);

                return;
            }

            $this->finishIfActive($conversion, ConversionStatus::Failed, $exception->getMessage(), $ffmpegOutput);
            Log::warning("Failed converting {$conversion->fileName()}: {$exception->getMessage()}", ['path' => $path]);
        } finally {
            if ($onStart !== null) {
                $onStart(null);
            }
        }
    }

    private function requeueAfterInterrupt(Conversion $conversion): void
    {
        if ($this->cancelRequested($conversion)) {
            EncodeScenes::forget($conversion->path);
            $conversion->finish(ConversionStatus::Cancelled);

            return;
        }

        $conversion->update([
            'status' => ConversionStatus::Queued,
            'phase_detail' => null,
            'steps' => null,
            'checks' => null,
            'command' => null,
            'ffmpeg_output' => null,
            'duration' => null,
            'seconds_done' => null,
            'speed' => null,
            'cancel_requested' => false,
            'started_at' => null,
            'paused_at' => null,
            'paused_seconds' => 0,
        ]);
    }

    private function claimForConverting(Conversion $conversion, FfmpegCommand $command, CompatibilityReport $report, ?float $duration, ConversionStatus $initialStatus = ConversionStatus::Converting): bool
    {
        $claimed = Conversion::query()
            ->whereKey($conversion->id)
            ->where('status', ConversionStatus::Queued->value)
            ->update([
                'status' => $initialStatus->value,
                'phase_detail' => null,
                'steps' => $command->steps->toJson(),
                'checks' => json_encode($report->checksAsArray(), JSON_THROW_ON_ERROR),
                'command' => $this->formatCommand($command),
                'duration' => $duration,
                'started_at' => now(),
            ]);

        if ($claimed === 0) {
            return false;
        }

        $conversion->refresh();

        return true;
    }

    private function syncConvertedMediaFile(Conversion $conversion, string $originalPath, string $replacementPath, PlaybackProfile $profile): void
    {
        $mediaFile = $this->resolveMediaFile($conversion, $originalPath);

        if ($mediaFile === null) {
            return;
        }

        $mediaFile->update([
            'path' => $replacementPath,
            'arr_path' => ReplaceOriginal::replacementPathFor($mediaFile->arr_path, $profile->container),
        ]);

        $this->analyseLibraryFile->handle($mediaFile, force: true);
    }

    private function syncSkippedMediaFile(Conversion $conversion, MediaInfo $info, PlaybackProfile $profile, string $path, ?Profile $profileModel = null): void
    {
        $mediaFile = $this->resolveMediaFile($conversion, $path);

        if ($mediaFile === null) {
            return;
        }

        clearstatcache(true, $path);
        $fileSize = File::isFile($path) ? File::size($path) : null;
        $fileMtime = File::isFile($path) ? File::lastModified($path) : null;

        $this->analyseLibraryFile->recordAnalysis($mediaFile, $info, $profile, $fileSize, $fileMtime, $profileModel);
    }

    private function resolveMediaFile(Conversion $conversion, string $path): ?MediaFile
    {
        if ($conversion->media_file_id !== null) {
            return MediaFile::query()->find($conversion->media_file_id);
        }

        return MediaFile::query()
            ->where('path', $path)
            ->when($conversion->arr_connection_id !== null, fn ($query) => $query->where('arr_connection_id', $conversion->arr_connection_id))
            ->first();
    }

    private function finishIfQueued(Conversion $conversion, ConversionStatus $status, ?string $error = null, ?CompatibilityReport $checks = null): void
    {
        Conversion::query()
            ->whereKey($conversion->id)
            ->where('status', ConversionStatus::Queued->value)
            ->update([
                'status' => $status->value,
                'checks' => $checks !== null ? json_encode($checks->checksAsArray(), JSON_THROW_ON_ERROR) : null,
                'error' => $error,
                'finished_at' => now(),
            ]);
    }

    private function finishIfActive(Conversion $conversion, ConversionStatus $status, ?string $error = null, ?string $ffmpegOutput = null): void
    {
        Conversion::query()
            ->whereKey($conversion->id)
            ->whereIn('status', ConversionStatus::active())
            ->update([
                'status' => $status->value,
                'phase_detail' => null,
                'paused_at' => null,
                'error' => $error,
                'ffmpeg_output' => $ffmpegOutput,
                'finished_at' => now(),
            ]);
    }

    private function cancelRequested(Conversion $conversion): bool
    {
        return (bool) Conversion::query()->whereKey($conversion->id)->value('cancel_requested');
    }

    private function formatCommand(FfmpegCommand $command): string
    {
        return CommandLine::format([config()->string('cidarr.ffmpeg'), ...$command->arguments]);
    }

    private function logPlan(MediaInfo $info, PlaybackProfile $profile, FfmpegCommand $command): void
    {
        $encoder = match (true) {
            ! $command->reencodesVideo() => 'the video is kept',
            $command->hardware === null => "{$command->optionValue('-c:v:0')} on the processor",
            default => "{$command->optionValue('-c:v:0')} on {$command->hardware->label()} {$command->hardware->device}",
        };

        Log::debug("Source {$info->fileName}: ".MediaDescription::of($info)->map(fn (string $description, string $label): string => "{$label}: {$description}")->join('; '));
        Log::debug("Profile {$profile->name}:", collect(get_object_vars($profile))
            ->except('name')
            ->map(fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value)
            ->all());
        Log::debug("Planned steps: {$command->steps->join(' ')}");
        Log::debug("Video encoder: {$encoder}");
    }

    private function logOutcome(MediaInfo $info, ?int $sizeBefore, ?int $sizeAfter, PhaseTimer $phases): void
    {
        $sizes = $sizeBefore && $sizeAfter !== null
            ? Number::fileSize($sizeBefore, maxPrecision: 1).' to '.Number::fileSize($sizeAfter, maxPrecision: 1)
                .' ('.Number::percentage(abs(1 - $sizeAfter / $sizeBefore) * 100, maxPrecision: 1).($sizeAfter > $sizeBefore ? ' larger' : ' smaller').')'
            : null;

        Log::debug("Finished {$info->fileName}: ".collect([$sizes, $phases->summary()])->filter()->join(', '));
    }

    /**
     * @return Closure(ConversionProgress): void
     */
    private function progressRecorder(Conversion $conversion): Closure
    {
        $recordedAt = Date::createFromTimestamp(0);
        $recordedSeconds = 0.0;

        return function (ConversionProgress $progress) use ($conversion, &$recordedAt, &$recordedSeconds): void {
            $startsNextStep = $progress->seconds < $recordedSeconds;

            if (! $startsNextStep && $recordedAt->diffInSeconds(now()) < self::PROGRESS_INTERVAL_SECONDS) {
                return;
            }

            $recordedAt = now();
            $recordedSeconds = $progress->seconds;
            $conversion->update(['seconds_done' => $progress->seconds, 'speed' => $progress->speed]);
        };
    }
}
