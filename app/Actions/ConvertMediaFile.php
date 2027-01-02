<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\EncodingSettings;
use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\MediaManagementSettings;
use App\Data\PlaybackProfile;
use App\Data\SceneEncodeResult;
use App\Data\SmartQualityResult;
use App\Enums\ContainerFormat;
use App\Enums\ConversionStatus;
use App\Exceptions\ConversionFailed;
use App\Exceptions\FfmpegFailed;
use App\Exceptions\ProbeFailed;
use App\Exceptions\ScenesNotSupported;
use App\Support\ConversionControl;
use App\Support\Processor;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

final readonly class ConvertMediaFile
{
    public function __construct(
        private BuildFfmpegCommand $buildFfmpegCommand,
        private RunFfmpeg $runFfmpeg,
        private ExtractExternalSubtitles $extractExternalSubtitles,
        private ClearMp4SubtitleEnabledFlags $clearMp4SubtitleEnabledFlags,
        private AnalyseMediaFile $analyseMediaFile,
        private VerifyConversion $verifyConversion,
        private ReplaceOriginal $replaceOriginal,
        private FindOptimalCrf $findOptimalCrf,
        private EncodeScenes $encodeScenes,
        private EncodeInTwoPasses $encodeInTwoPasses,
    ) {}

    public function plan(MediaInfo $source, PlaybackProfile $profile, string $input, string $output, bool $forceReencode = false): FfmpegCommand
    {
        return $this->buildFfmpegCommand->handle($source, $profile, $input, self::partialPathFor($output), $forceReencode, EncodingSettings::current()->encoderFor($profile), Processor::threads());
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     */
    public function handle(MediaInfo $source, PlaybackProfile $profile, FfmpegCommand $command, string $output, ?Closure $onProgress = null): void
    {
        $this->convertAndPlace($source, $profile, $command, $output, $onProgress, null, null, null, null, null, null, function (array $extractedSubtitles) use ($command, $output): void {
            try {
                $moved = File::move($command->output, $output);
            } catch (Throwable) {
                $moved = false;
            }

            if (! $moved) {
                throw new ConversionFailed($output, 'Could not move the converted file into place.');
            }

            $this->extractExternalSubtitles->place($extractedSubtitles, File::dirname($output));
        });
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(ConversionStatus): void)|null  $onPhase
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(string): void)|null  $onOutput
     * @param  (Closure(string): void)|null  $onPhaseDetail
     * @param  (Closure(FfmpegCommand): void)|null  $onCommandUpdated
     */
    public function replace(
        MediaInfo $source,
        PlaybackProfile $profile,
        FfmpegCommand $command,
        string $original,
        bool $useRecycleBin,
        ?Closure $onProgress = null,
        ?Closure $onPhase = null,
        ?Closure $onStart = null,
        ?MediaManagementSettings $settings = null,
        ?Closure $onOutput = null,
        ?Closure $onPhaseDetail = null,
        ?Closure $onCommandUpdated = null,
        ?ConversionControl $control = null,
    ): ?string {
        $recycled = null;
        $fingerprint = $this->fingerprint($original);

        $this->convertAndPlace($source, $profile, $command, $original, $onProgress, $onPhase, $onStart, $onOutput, $onPhaseDetail, $onCommandUpdated, $control, function (array $extractedSubtitles) use ($command, $original, $profile, $useRecycleBin, $settings, $fingerprint, &$recycled): void {
            if ($this->fingerprint($original) !== $fingerprint) {
                throw new ConversionFailed($original, 'The source file changed while Cidarr was converting it, so the original was left untouched.');
            }

            $originalMtime = File::isFile($original) ? File::lastModified($original) : null;
            $recycled = $this->replaceOriginal->handle($original, $command->output, $useRecycleBin, $settings, $profile->container);
            $this->extractExternalSubtitles->place($extractedSubtitles, File::dirname($original), $originalMtime, $settings);
        });

        return $recycled;
    }

    public static function partialPathFor(string $output): string
    {
        return File::dirname($output).'/.'.File::basename($output).'.partial';
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(ConversionStatus): void)|null  $onPhase
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(string): void)|null  $onOutput
     * @param  (Closure(string): void)|null  $onPhaseDetail
     * @param  (Closure(FfmpegCommand): void)|null  $onCommandUpdated
     * @param  Closure(array<int, array{partial: string, fileName: string}>): void  $place
     */
    private function convertAndPlace(
        MediaInfo $source,
        PlaybackProfile $profile,
        FfmpegCommand $command,
        string $target,
        ?Closure $onProgress,
        ?Closure $onPhase,
        ?Closure $onStart,
        ?Closure $onOutput,
        ?Closure $onPhaseDetail,
        ?Closure $onCommandUpdated,
        ?ConversionControl $control,
        Closure $place,
    ): void {
        $extractedSubtitles = [];

        try {
            $encoded = false;

            while (! $encoded) {
                try {
                    $this->encodeAndVerify($source, $profile, $command, $target, $onProgress, $onPhase, $onStart, $onOutput, $onPhaseDetail, $onCommandUpdated, $control, $extractedSubtitles);
                    $encoded = true;
                } catch (FfmpegFailed|ProbeFailed|ConversionFailed $exception) {
                    if ($command->fallback === null) {
                        throw $exception;
                    }

                    if ($onPhase !== null) {
                        $onPhase(ConversionStatus::Converting);
                    }

                    File::delete($command->output);
                    $this->extractExternalSubtitles->cleanup($extractedSubtitles);
                    $extractedSubtitles = [];

                    $command = $this->fallback($command, $command->fallback, $exception, $source);

                    if ($onCommandUpdated !== null) {
                        $onCommandUpdated($command);
                    }
                }
            }

            if ($onPhase !== null) {
                $onPhase(ConversionStatus::Replacing);
            }

            $place($extractedSubtitles);

            if ($command->input !== null) {
                EncodeScenes::forget($command->input);
            }
        } catch (FfmpegFailed $exception) {
            if ($onOutput !== null && $exception->output !== null) {
                $onOutput($exception->output);
            }

            throw new ConversionFailed($target, $exception->getMessage());
        } catch (ProbeFailed $exception) {
            throw new ConversionFailed($target, $exception->getMessage());
        } finally {
            File::delete($command->output);
            $this->extractExternalSubtitles->cleanup($extractedSubtitles);
        }
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(ConversionStatus): void)|null  $onPhase
     * @param  (Closure(Closure(): void): void)|null  $onStart
     * @param  (Closure(string): void)|null  $onOutput
     * @param  (Closure(string): void)|null  $onPhaseDetail
     * @param  (Closure(FfmpegCommand): void)|null  $onCommandUpdated
     * @param  array<int, array{partial: string, fileName: string}>  $extractedSubtitles
     */
    private function encodeAndVerify(
        MediaInfo $source,
        PlaybackProfile $profile,
        FfmpegCommand $command,
        string $target,
        ?Closure $onProgress,
        ?Closure $onPhase,
        ?Closure $onStart,
        ?Closure $onOutput,
        ?Closure $onPhaseDetail,
        ?Closure $onCommandUpdated,
        ?ConversionControl $control,
        array &$extractedSubtitles,
    ): void {
        $step = '';

        if ($profile->smartQuality && $command->reencodesVideo()) {
            $scenes = null;

            if ($profile->perSceneQuality) {
                if ($onPhase !== null) {
                    $onPhase(ConversionStatus::Converting);
                }

                $scenes = $this->encodeScenes($source, $profile, $command, $onPhaseDetail, $onProgress, $onStart, $control);
            }

            if ($scenes instanceof SceneEncodeResult) {
                $command = $scenes->command;
                $step = "Step {$scenes->steps} of {$scenes->steps}: ";
            } else {
                if ($onPhase !== null) {
                    $onPhase(ConversionStatus::Sampling);
                }

                $smart = $this->findOptimalCrf->handle(
                    $source,
                    $profile,
                    $command,
                    File::dirname($command->output),
                    onProgress: $onPhaseDetail,
                    onStart: $onStart,
                    control: $control,
                );

                $command = $this->withSmartQuality($command, $smart, $source, $scenes);
            }

            if ($onCommandUpdated !== null) {
                $onCommandUpdated($command);
            }

            if ($onPhase !== null) {
                $onPhase(ConversionStatus::Converting);
            }

            if ($onPhaseDetail !== null && $scenes instanceof SceneEncodeResult) {
                $onPhaseDetail("{$step}Joining the scenes");
            }
        }

        $onFinishing = $onPhaseDetail === null ? null : fn () => $onPhaseDetail("{$step}Finishing the file");

        $output = $command->isTwoPass()
            ? $this->encodeInTwoPasses->handle($command, $source->duration, $onProgress, $onPhaseDetail, $onStart, $control, $onFinishing)
            : $this->runFfmpeg->handle($command, $onProgress, $onStart, $control, $onFinishing);

        if ($onOutput !== null && $output !== null) {
            $onOutput($output);
        }

        if ($command->externalSubtitles->isNotEmpty() && $command->input !== null) {
            $extractedSubtitles = $this->extractExternalSubtitles->handle(
                $command->input,
                File::dirname($command->output),
                $command->externalSubtitles,
            );
        }

        if ($profile->container === ContainerFormat::Mp4) {
            $this->clearMp4SubtitleEnabledFlags->handle($command->output, $command->subtitleEnabledFlags());
        }

        if ($onPhase !== null) {
            $onPhase(ConversionStatus::Verifying);
        }

        $problems = $this->verifyConversion->handle($source, $this->analyseMediaFile->handle($command->output), $command, $profile);

        if ($problems->isNotEmpty()) {
            if ($command->input !== null) {
                EncodeScenes::forget($command->input);
            }

            throw new ConversionFailed($target, $problems->join(' '));
        }
    }

    private function fallback(FfmpegCommand $failed, FfmpegCommand $fallback, Throwable $exception, MediaInfo $source): FfmpegCommand
    {
        $change = $failed->hardware?->filters !== null
            ? 'Filters on the graphics card failed, so the processor prepared the picture instead'
            : "{$failed->hardware?->label()} encoding failed, so the processor encoded this video instead";

        Log::warning("{$source->fileName}: {$change}: {$exception->getMessage()}");

        return $fallback->withStep("{$change}: ".Str::limit(Str::after($exception->getMessage(), "{$failed->output}: "), 200));
    }

    /**
     * @param  (Closure(string): void)|null  $onDetail
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     * @param  (Closure(Closure(): void): void)|null  $onStart
     */
    private function encodeScenes(MediaInfo $source, PlaybackProfile $profile, FfmpegCommand $command, ?Closure $onDetail, ?Closure $onProgress, ?Closure $onStart, ?ConversionControl $control): SceneEncodeResult|string
    {
        try {
            $scenes = $this->encodeScenes->handle($source, $profile, $command, $onDetail, $onProgress, $onStart, $control);

            Log::info("Encoded {$source->fileName} in {$scenes->sceneCount} scenes with CRF {$scenes->lowestCrf} to {$scenes->highestCrf}.");

            return $scenes;
        } catch (ScenesNotSupported $exception) {
            Log::warning("{$source->fileName} can't be encoded scene by scene because {$exception->getMessage()}. Using one CRF for the whole video instead.");

            return $exception->getMessage();
        }
    }

    private function withSmartQuality(FfmpegCommand $command, SmartQualityResult $smart, MediaInfo $source, ?string $notPerSceneReason): FfmpegCommand
    {
        if ($smart->vmaf === null && $notPerSceneReason === null) {
            return $command;
        }

        if ($smart->vmaf !== null) {
            Log::info("Smart quality selected CRF {$smart->crf} (VMAF {$smart->vmaf}) for {$source->fileName}.");
        }

        return $command->withCrf($smart->crf, collect([
            "CRF {$smart->crf}",
            $smart->vmaf !== null ? 'VMAF '.Number::format($smart->vmaf, maxPrecision: 1)." from {$smart->sampleCount} samples" : null,
            $notPerSceneReason !== null ? "not per scene because {$notPerSceneReason}" : null,
        ])->filter()->join(', '));
    }

    /**
     * @return array{size: int, mtime: int, inode: int|false}|null
     */
    private function fingerprint(string $path): ?array
    {
        clearstatcache(true, $path);

        if (! File::isFile($path)) {
            return null;
        }

        return [
            'size' => File::size($path),
            'mtime' => File::lastModified($path),
            'inode' => @fileinode($path),
        ];
    }
}
