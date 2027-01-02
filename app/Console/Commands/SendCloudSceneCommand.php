<?php

namespace App\Console\Commands;

use App\Actions\CutScene;
use App\Data\CloudScene;
use App\Data\EncodingSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

#[Signature('cidarr:send-cloud-scene {job : The cloud job the scene belongs to} {path : The file that describes the scene}')]
#[Description('Cut one scene out of a video, upload it and start encoding it in the cloud')]
#[Hidden]
class SendCloudSceneCommand extends Command
{
    public function handle(CutScene $cutScene): int
    {
        $job = (string) $this->argument('job');
        $path = (string) $this->argument('path');
        $cutPath = "{$path}.cut";

        try {
            $cloudScene = CloudScene::read($path);
            $number = $cloudScene->scene->number;
            $encoder = EncodingSettings::current()->cloudEncoder();

            $cutScene->handle($cloudScene->input, $cloudScene->stream, $cloudScene->scene, $cutPath);
            $parts = $encoder->send($job, $number, $cutPath);
            $encoder->start($job, $number, $cloudScene->instance, [...$cloudScene->instructions, 'parts' => $parts]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->output->getErrorStyle()->writeln($exception->getMessage());

            return self::FAILURE;
        } finally {
            File::delete([$path, $cutPath]);
        }
    }
}
