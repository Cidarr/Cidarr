<?php

namespace App\Actions;

use App\Data\CompatibilityReport;
use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Data\MediaManagementSettings;
use App\Data\PlaybackProfile;
use App\Enums\ConversionStatus;
use App\Exceptions\ConversionCancelled;
use App\Exceptions\ConversionFailed;
use App\Exceptions\ConversionInterrupted;
use App\Exceptions\ProbeFailed;
use App\Exceptions\ReplaceFailed;
use App\Models\Conversion;
use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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
        $replacement = ReplaceOriginal::replacementPathFor($path);
        $mediaManagement = MediaManagementSettings::current();
        $useRecycleBin = $mediaManagement->recycleBin;
        $ffmpegOutput = null;

        try {
            $info = $this->analyseMediaFile->handle($path);
            $profile = PlaybackProfile::universal();
            $report = $this->checkPlaybackCompatibility->handle($info, $profile);

            if ($report->playsEverywhere()) {
                $this->finishIfQueued($conversion, ConversionStatus::Skipped, checks: $report);
                Log::info("Skipped {$conversion->fileName()}: already plays everywhere.", ['path' => $path]);

                return;
            }

            if ($info->primaryVideo() === null) {
                $this->finishIfQueued($conversion, ConversionStatus::Failed, 'There is no video track to convert.', $report);

                return;
            }

            $this->replaceOriginal->recycleBinPathFor($path, $useRecycleBin);
            $this->checkFreeDiskSpace->handle($path, $mediaManagement);

            if ($isInterrupted !== null && $isInterrupted()) {
                return;
            }

            $command = $this->convertMediaFile->plan($info, $profile, $path, $replacement);

            if (! $this->claimForConverting($conversion, $command, $report, $info->duration)) {
                return;
            }

            $recycled = $this->convertMediaFile->replace(
                $info,
                $profile,
                $command,
                $path,
                useRecycleBin: $useRecycleBin,
                onProgress: $this->progressRecorder($conversion),
                onPhase: function (ConversionStatus $phase) use ($conversion, $isInterrupted, $onStart): void {
                    if ($onStart !== null) {
                        $onStart(null);
                    }

                    if ($this->cancelRequested($conversion)) {
                        throw new ConversionCancelled;
                    }

                    if ($isInterrupted !== null && $isInterrupted()) {
                        throw new ConversionInterrupted;
                    }

                    $conversion->update(['status' => $phase]);
                },
                onStart: $onStart,
                settings: $mediaManagement,
                onOutput: static function (string $output) use (&$ffmpegOutput): void {
                    $ffmpegOutput = $output;
                },
            );

            $conversion->finish(ConversionStatus::Done, attributes: [
                'output_path' => $replacement,
                'recycled_path' => $recycled,
                'ffmpeg_output' => $ffmpegOutput,
            ]);

            Log::info("Converted {$conversion->fileName()}.", [
                'output_path' => $replacement,
                'recycled_path' => $recycled,
            ]);

            $this->rescanArrItem->handle($conversion);
        } catch (ConversionCancelled) {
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
            $conversion->finish(ConversionStatus::Cancelled);

            return;
        }

        $conversion->update([
            'status' => ConversionStatus::Queued,
            'steps' => null,
            'checks' => null,
            'command' => null,
            'ffmpeg_output' => null,
            'duration' => null,
            'seconds_done' => null,
            'speed' => null,
            'cancel_requested' => false,
            'started_at' => null,
        ]);
    }

    private function claimForConverting(Conversion $conversion, FfmpegCommand $command, CompatibilityReport $report, ?float $duration): bool
    {
        $claimed = Conversion::query()
            ->whereKey($conversion->id)
            ->where('status', ConversionStatus::Queued->value)
            ->update([
                'status' => ConversionStatus::Converting->value,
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
        return collect([config()->string('cidarr.ffmpeg'), ...$command->arguments])
            ->map(fn (string $argument): string => Str::isMatch('/[\s"\'\\\\]/', $argument) ? escapeshellarg($argument) : $argument)
            ->join(' ');
    }

    /**
     * @return Closure(ConversionProgress): void
     */
    private function progressRecorder(Conversion $conversion): Closure
    {
        $recordedAt = Date::createFromTimestamp(0);

        return function (ConversionProgress $progress) use ($conversion, &$recordedAt): void {
            if ($recordedAt->diffInSeconds(now()) < self::PROGRESS_INTERVAL_SECONDS) {
                return;
            }

            $recordedAt = now();
            $conversion->update(['seconds_done' => $progress->seconds, 'speed' => $progress->speed]);

            if ($this->cancelRequested($conversion)) {
                throw new ConversionCancelled;
            }
        };
    }
}
