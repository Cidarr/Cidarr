<?php

namespace Database\Factories;

use App\Models\ArrConnection;
use App\Models\Movie;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Movie>
 */
class MovieFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->sentence(3);

        return [
            'arr_connection_id' => ArrConnection::factory(),
            'arr_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'title' => $title,
            'sort_title' => Str::lower($title),
            'year' => fake()->numberBetween(1980, 2026),
            'studio' => fake()->company(),
            'status' => 'released',
            'arr_monitored' => true,
            'managed' => true,
        ];
    }
}
