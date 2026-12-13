<?php

namespace Database\Factories;

use App\Models\Episode;
use App\Models\Series;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Episode>
 */
class EpisodeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'series_id' => Series::factory(),
            'arr_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'season_number' => 1,
            'episode_number' => fake()->unique()->numberBetween(1, 1000),
            'title' => fake()->sentence(3),
            'arr_monitored' => true,
            'managed' => true,
        ];
    }
}
