<?php

namespace Database\Factories;

use App\Enums\UploadStatus;
use App\Models\ArrConnection;
use App\Models\ServiceConnection;
use App\Models\Upload;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\File;

/**
 * @extends Factory<Upload>
 */
class UploadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service_connection_id' => ServiceConnection::factory(),
            'arr_connection_id' => ArrConnection::factory(),
            'path' => '/media/movies/'.fake()->unique()->slug(3).'.mp4',
            'status' => UploadStatus::Queued,
            'size' => 1_500_000_000,
            'queued_at' => now(),
        ];
    }

    public function uploaded(): static
    {
        return $this->state([
            'status' => UploadStatus::Uploaded,
            'object_key' => fn (array $attributes): string => File::basename($attributes['path']),
            'objects' => fn (array $attributes): array => [['key' => File::basename($attributes['path']), 'size' => $attributes['size'], 'modified_at' => 1_700_000_000]],
            'stored_size' => fn (array $attributes): int => $attributes['size'],
            'file_size' => fn (array $attributes): int => $attributes['size'],
            'file_mtime' => 1_700_000_000,
            'finished_at' => now(),
        ]);
    }
}
