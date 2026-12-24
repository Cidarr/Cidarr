<?php

namespace App\Actions;

use App\Data\ConversionProgress;
use App\Data\FfmpegCommand;
use App\Data\MediaInfo;
use App\Data\MediaManagementSettings;
use App\Data\PlaybackProfile;
use App\Enums\ContainerFormat;
use App\Enums\ConversionStatus;
use App\Exceptions\ConversionFailed;
use App\Exceptions\FfmpegFailed;
use App\Exceptions\ProbeFailed;
use Closure;
use Illuminate\Support\Facades\File;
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
    ) {}

    public function plan(MediaInfo $source, PlaybackProfile $profile, string $input, string $output): FfmpegCommand
    {
        return $this->buildFfmpegCommand->handle($source, $profile, $input, self::partialPathFor($output));
    }

    /**
     * @param  (Closure(ConversionProgress): void)|null  $onProgress
     */
    public function handle(MediaInfo $source, PlaybackProfile $profile, FfmpegCommand $command, string $output, ?Closure $onProgress = null): void
    {
        $this->convertAndPlace($source, $profile, $command, $output, $onProgress, null, null, null, function (array $extractedSubtitles) use ($command, $output): void {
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
    ): ?string {
        $recycled = null;
        $fingerprint = $this->fingerprint($original);

        $this->convertAndPlace($source, $profile, $command, $original, $onProgress, $onPhase, $onStart, $onOutput, function (array $extractedSubtitles) use ($command, $original, $profile, $useRecycleBin, $settings, $fingerprint, &$recycled): void {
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
        Closure $place,
    ): void {
        $extractedSubtitles = [];

        try {
            $output = $this->runFfmpeg->handle($command, $onProgress, $onStart);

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
                throw new ConversionFailed($target, $problems->join(' '));
            }

            if ($onPhase !== null) {
                $onPhase(ConversionStatus::Replacing);
            }

            $place($extractedSubtitles);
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
