<?php

namespace Database\Factories;

use App\Enums\MediaFileStatus;
use App\Models\ArrConnection;
use App\Models\MediaFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MediaFile>
 */
class MediaFileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $path = '/media/movies/'.fake()->slug(3).'.mkv';

        return [
            'arr_connection_id' => ArrConnection::factory(),
            'arr_file_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'arr_path' => $path,
            'path' => $path,
            'quality' => 'Bluray-1080p',
            'size' => 1_500_000_000,
            'status' => MediaFileStatus::Pending,
        ];
    }

    public function matchesProfile(): static
    {
        return $this->state([
            'status' => MediaFileStatus::MatchesProfile,
            'analysed_at' => now(),
        ]);
    }

    public function needsWork(): static
    {
        return $this->state([
            'status' => MediaFileStatus::NeedsWork,
            'analysed_at' => now(),
        ]);
    }
}
