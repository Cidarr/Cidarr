<?php

namespace Database\Factories;

use App\Models\ArrConnection;
use App\Models\Series;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Series>
 */
class SeriesFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->sentence(2);

        return [
            'arr_connection_id' => ArrConnection::factory()->sonarr(),
            'arr_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'title' => $title,
            'sort_title' => Str::lower($title),
            'year' => fake()->numberBetween(1990, 2026),
            'network' => fake()->company(),
            'status' => 'continuing',
            'series_type' => 'standard',
            'arr_monitored' => true,
            'managed' => true,
        ];
    }
}
