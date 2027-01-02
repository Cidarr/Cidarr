<?php

namespace App\Console\Commands;

use App\Actions\EncodeCloudScene;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Fluent;

#[Signature('cidarr:encode-cloud-scene {files : The address of the files of the scene} {instructions : How to encode the scene, as JSON}')]
#[Description('Encode one scene, inside a container that the Cloudflare Worker started')]
#[Hidden]
class EncodeCloudSceneCommand extends Command
{
    public function handle(EncodeCloudScene $encodeCloudScene): int
    {
        /** @var array<string, mixed> $instructions */
        $instructions = json_decode((string) $this->argument('instructions'), true, flags: JSON_THROW_ON_ERROR);

        $encodeCloudScene->handle((string) $this->argument('files'), new Fluent($instructions));

        return self::SUCCESS;
    }
}
