<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\ConvertMediaFile;
use App\Actions\EncodeScenes;
use App\Actions\ReplaceOriginal;
use App\Data\ConversionProgress;
use App\Enums\ContainerFormat;
use App\Exceptions\ConversionFailed;
use App\Exceptions\ProbeFailed;
use App\Exceptions\ReplaceFailed;
use App\Models\Profile;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;

#[Signature('cidarr:convert {path : The media file to convert} {output? : Where to write the converted file (default: next to the source, as .mp4)} {--profile= : The profile name to convert with (defaults to the active default profile)} {--force : Overwrite the output when it already exists} {--replace : Replace the original with the converted file; the original is deleted} {--recycle-bin : With --replace, keep the original in the recycle bin instead of deleting it}')]
#[Description('Convert a media file to match a playback profile, and verify the result. The source is only changed with --replace.')]
class ConvertMedia extends Command
{
    private const int PROGRESS_STEPS = 1000;

    public function handle(AnalyseMediaFile $analyseMediaFile, CheckPlaybackCompatibility $checkPlaybackCompatibility, ConvertMediaFile $convertMediaFile, ReplaceOriginal $replaceOriginal): int
    {
        $path = (string) $this->argument('path');

        if (! File::isFile($path)) {
            $this->components->error("File not found: {$path}");

            return self::FAILURE;
        }

        $profileOption = $this->option('profile');
        $profile = Profile::resolvePlaybackProfile(is_string($profileOption) ? $profileOption : null);

        if ($profile === null) {
            $this->components->error("Profile not found: {$profileOption}");

            return self::FAILURE;
        }

        $replace = (bool) $this->option('replace');
        $useRecycleBin = (bool) $this->option('recycle-bin');
        $output = $replace
            ? ReplaceOriginal::replacementPathFor($path, $profile->container)
            : (string) ($this->argument('output') ?? BuildFfmpegCommand::defaultOutputFor($path, $profile->container));
        $outputProblem = $replace
            ? $this->replaceProblem($replaceOriginal, $path, $useRecycleBin, $profile->container)
            : $this->outputProblem($path, $output);

        if ($outputProblem !== null) {
            $this->components->error($outputProblem);

            return self::FAILURE;
        }

        try {
            $info = $analyseMediaFile->handle($path);
        } catch (ProbeFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("  <options=bold>{$info->fileName}</> <fg=gray>· {$profile->name} profile</>");

        if ($checkPlaybackCompatibility->handle($info, $profile)->playsEverywhere()) {
            $this->line("  <fg=green>Matches the {$profile->name} profile, nothing to do.</>");
            $this->newLine();

            return self::SUCCESS;
        }

        if ($info->primaryVideo() === null) {
            $this->components->error('There is no video track to convert.');

            return self::FAILURE;
        }

        $command = $convertMediaFile->plan($info, $profile, $path, $output);

        foreach ($command->steps as $step) {
            $this->line("  <fg=gray>-</> {$step}");
        }

        $this->newLine();

        $startedAt = now();
        $originalSize = File::size($path);
        $recycled = null;
        $progressBar = $this->output->createProgressBar(self::PROGRESS_STEPS);
        $progressBar->setFormat('  [%bar%] %percent:3s%% %message%');
        $progressBar->setMessage('');
        $progressBar->start();

        $this->trap([SIGINT, SIGTERM], function () use ($command, $path): never {
            File::delete($command->output);
            EncodeScenes::forget($path);

            exit(self::FAILURE);
        });

        try {
            $onProgress = function (ConversionProgress $progress) use ($progressBar, $info): void {
                $secondsLeft = $progress->secondsLeft($info->duration);

                $progressBar->setMessage(collect([
                    $this->clock($progress->seconds).($info->duration ? ' of '.$this->clock($info->duration) : ''),
                    $progress->speed === null ? null : Number::format($progress->speed, 1).'×',
                    $secondsLeft === null ? null : $this->clock($secondsLeft).' left',
                ])->filter()->join(' · '));
                $progressBar->setProgress($info->duration ? (int) min(self::PROGRESS_STEPS, $progress->seconds / $info->duration * self::PROGRESS_STEPS) : 0);
            };

            if ($replace) {
                $recycled = $convertMediaFile->replace($info, $profile, $command, $path, $useRecycleBin, $onProgress);
            } else {
                $convertMediaFile->handle($info, $profile, $command, $output, $onProgress);
            }
        } catch (ConversionFailed|ReplaceFailed $exception) {
            $progressBar->clear();
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $progressBar->finish();
        $this->newLine(2);
        $this->line('  <fg=green>'.($replace ? 'Replaced with the verified conversion:' : 'Converted and verified:').'</> '.$output);

        if ($replace) {
            $this->line($recycled === null ? '  <fg=gray>The original was deleted.</>' : "  <fg=gray>The original is in the recycle bin:</> {$recycled}");
        }

        $this->line('  <fg=gray>'.Number::fileSize($originalSize, 1).' → '.Number::fileSize(File::size($output), 1).' in '.$startedAt->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE, short: true, parts: 2).'</>');
        $this->newLine();

        return self::SUCCESS;
    }

    private function replaceProblem(ReplaceOriginal $replaceOriginal, string $path, bool $useRecycleBin, ContainerFormat $container): ?string
    {
        if ($this->argument('output') !== null) {
            return 'Leave out the output when using --replace: the converted file takes the place of the original.';
        }

        try {
            $replaceOriginal->recycleBinPathFor($path, $useRecycleBin, $container);
        } catch (ReplaceFailed $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function outputProblem(string $path, string $output): ?string
    {
        if ($this->option('recycle-bin')) {
            return '--recycle-bin only works together with --replace.';
        }

        if (! File::isDirectory(File::dirname($output))) {
            return 'The output folder does not exist: '.File::dirname($output);
        }

        if (! File::exists($output)) {
            return null;
        }

        if (realpath($output) === realpath($path)) {
            return 'The output can not be the source file.';
        }

        return $this->option('force') ? null : "The output already exists: {$output}. Use --force to overwrite it";
    }

    private function clock(float $seconds): string
    {
        return CarbonInterval::seconds((int) $seconds)->cascade()->format('%H:%I:%S');
    }
}
