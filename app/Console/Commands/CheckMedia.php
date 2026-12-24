<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Actions\CheckPlaybackCompatibility;
use App\Actions\PickMainAudioTracks;
use App\Enums\ProblemArea;
use App\Exceptions\ProbeFailed;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

#[Signature('cidarr:check {path : The media file to check} {--profile= : The profile name to check against (defaults to the active default profile)}')]
#[Description('Check whether a media file matches a playback profile, and explain what would need to change')]
class CheckMedia extends Command
{
    public function handle(AnalyseMediaFile $analyseMediaFile, CheckPlaybackCompatibility $checkPlaybackCompatibility): int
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

        try {
            $info = $analyseMediaFile->handle($path);
        } catch (ProbeFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $report = $checkPlaybackCompatibility->handle($info, $profile);

        $this->newLine();
        $this->line("  <options=bold>{$info->fileName}</> <fg=gray>· {$report->profile->name} profile</>");
        $this->line($report->playsEverywhere()
            ? "  <fg=green>Matches the {$profile->name} profile, nothing to do.</>"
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
