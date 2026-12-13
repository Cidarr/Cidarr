<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Actions\BuildFfmpegCommand;
use App\Actions\CheckPlaybackCompatibility;
use App\Data\PlaybackProfile;
use App\Exceptions\ProbeFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

#[Signature('cidarr:plan {path : The media file to plan} {output? : Where the converted file would go (default: next to the source, as .mp4)}')]
#[Description('Show the steps and the exact ffmpeg command that would make a media file play everywhere, without running it')]
class PlanMedia extends Command
{
    public function handle(AnalyseMediaFile $analyseMediaFile, CheckPlaybackCompatibility $checkPlaybackCompatibility, BuildFfmpegCommand $buildFfmpegCommand): int
    {
        $path = (string) $this->argument('path');

        if (! File::isFile($path)) {
            $this->components->error("File not found: {$path}");

            return self::FAILURE;
        }

        try {
            $info = $analyseMediaFile->handle($path);
        } catch (ProbeFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $profile = PlaybackProfile::universal();

        $this->newLine();
        $this->line("  <options=bold>{$info->fileName}</> <fg=gray>· {$profile->name} profile</>");

        if ($checkPlaybackCompatibility->handle($info, $profile)->playsEverywhere()) {
            $this->line('  <fg=green>Plays everywhere, nothing to do.</>');
            $this->newLine();

            return self::SUCCESS;
        }

        if ($info->primaryVideo() === null) {
            $this->components->error('There is no video track to convert.');

            return self::FAILURE;
        }

        $output = (string) ($this->argument('output') ?? BuildFfmpegCommand::defaultOutputFor($path));
        $command = $buildFfmpegCommand->handle($info, $profile, $path, $output);

        foreach ($command->steps as $step) {
            $this->line("  <fg=gray>-</> {$step}");
        }

        $this->newLine();
        $this->line('  <fg=gray>'.new Process([config()->string('cidarr.ffmpeg'), ...$command->arguments])->getCommandLine().'</>');
        $this->newLine();

        return self::SUCCESS;
    }
}
