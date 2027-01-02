<?php

namespace App\Data;

use Illuminate\Support\Facades\File;

final readonly class CloudScene
{
    /**
     * @param  array{vcpu: int, memoryMib: int, diskMb: int}  $instance
     * @param  array<string, mixed>  $instructions
     */
    public function __construct(
        public string $input,
        public int $stream,
        public Scene $scene,
        public array $instance,
        public array $instructions,
    ) {}

    public function save(string $path): void
    {
        File::put($path, collect([...get_object_vars($this), 'scene' => $this->scene->toArray()])->toJson(JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function read(string $path): self
    {
        /** @var array{input: string, stream: int, scene: array{number: int, start: float, end: float|null, frameCount: int, duration: float}, instance: array{vcpu: int, memoryMib: int, diskMb: int}, instructions: array<string, mixed>} $saved */
        $saved = File::json($path);

        return new self(...[...$saved, 'scene' => Scene::fromArray($saved['scene'])]);
    }
}
