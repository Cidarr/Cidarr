<?php

namespace App\Console\Commands;

use App\Actions\AnalyseMediaFile;
use App\Exceptions\ProbeFailed;
use App\Support\MediaDescription;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

#[Signature('cidarr:probe {path : The media file to analyse}')]
#[Description('Analyse a media file and show its container and tracks')]
class ProbeMedia extends Command
{
    public function handle(AnalyseMediaFile $analyseMediaFile): int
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

        $this->newLine();
        $this->line("  <fg=green;options=bold>{$info->fileName}</>");
        MediaDescription::of($info)->each(fn (string $description, string $label) => $this->detail($label, $description));
        $this->newLine();

        return self::SUCCESS;
    }

    private function detail(string $label, string $value): void
    {
        $this->line('  <fg=gray>'.Str::padRight($label, 14).'</>'.$value);
    }
}
