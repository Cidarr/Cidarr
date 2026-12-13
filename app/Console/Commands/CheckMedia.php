<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\PickMainAudioTracks;
use App\Data\PlaybackProfile;
use App\Enums\ProblemArea;
use App\Exceptions\ProbeFailed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

#[Signature('cidarr:check {path : The media file to check}')]
#[Description('Check whether a media file plays everywhere, and explain what would need to change')]
class CheckMedia extends Command
{
    public function handle(AnalyseMediaFile $analyseMediaFile, CheckPlaybackCompatibility $checkPlaybackCompatibility): int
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

        $report = $checkPlaybackCompatibility->handle($info, PlaybackProfile::universal());

        $this->newLine();
        $this->line("  <options=bold>{$info->fileName}</> <fg=gray>· {$report->profile->name} profile</>");
        $this->line($report->playsEverywhere()
            ? '  <fg=green>Plays everywhere, nothing to do.</>'
            : '  <fg=yellow>Needs work:</>');

        foreach (ProblemArea::cases() as $area) {
            foreach ($report->reasonsFor($area) as $reason) {
                $this->line('  <fg=gray>'.Str::padRight($area->label(), 12).'</>'.$reason);
            }
        }

        foreach ($report->notes as $note) {
            $this->line('  <fg=gray>'.Str::padRight('Note', 12).'</>'.$note);
        }

        if ($report->mainAudioTracks->isNotEmpty()) {
            $this->newLine();

            foreach ($report->mainAudioTracks as $language => $track) {
                $this->line('  <fg=gray>'.Str::padRight('Main audio', 12).'</>'.PickMainAudioTracks::languageName($language).": {$track->describe()}");
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
