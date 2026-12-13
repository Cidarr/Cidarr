<?php

namespace App\Console\Commands;

use App\Actions\QueueConversion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('cidarr:queue {path : The media file to convert in the background}')]
#[Description('Queue a media file for conversion; the encoder replaces the original once the result is verified')]
class QueueMedia extends Command
{
    public function handle(QueueConversion $queueConversion): int
    {
        $path = (string) $this->argument('path');
        $resolved = realpath($path);

        if ($resolved === false || ! File::isFile($resolved)) {
            $this->components->error("File not found: {$path}");

            return self::FAILURE;
        }

        $conversion = $queueConversion->handle($resolved);

        $conversion->wasRecentlyCreated
            ? $this->components->info("Queued {$conversion->fileName()} as conversion #{$conversion->id}.")
            : $this->components->warn("{$conversion->fileName()} is already in the queue as conversion #{$conversion->id} ({$conversion->status->label()}).");

        return self::SUCCESS;
    }
}
