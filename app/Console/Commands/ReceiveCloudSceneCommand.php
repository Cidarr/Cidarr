<?php

namespace App\Console\Commands;

use App\Data\EncodingSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

#[Signature('cidarr:receive-cloud-scene {job : The cloud job the scene belongs to} {scene : The number of the scene} {parts : The number of parts to download} {size : The size in bytes} {path : Where to save the scene}')]
#[Description('Download one scene that was encoded in the cloud')]
#[Hidden]
class ReceiveCloudSceneCommand extends Command
{
    public function handle(): int
    {
        $job = (string) $this->argument('job');
        $scene = (int) $this->argument('scene');
        $path = (string) $this->argument('path');
        $partialPath = "{$path}.partial";

        try {
            $encoder = EncodingSettings::current()->cloudEncoder();

            $encoder->receive($job, $scene, (int) $this->argument('parts'), (int) $this->argument('size'), $partialPath);
            File::move($partialPath, $path);
            rescue(fn () => $encoder->forget($job, $scene), report: false);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->output->getErrorStyle()->writeln($exception->getMessage());

            return self::FAILURE;
        } finally {
            File::delete($partialPath);
        }
    }
}
