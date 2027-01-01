<?php

namespace Database\Factories;

use App\Enums\ServiceConnectionType;
use App\Models\ServiceConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceConnection>
 */
class ServiceConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ServiceConnectionType::S3,
            'name' => fake()->unique()->words(2, true),
            'enabled' => true,
            'on_import' => true,
            'on_conversion' => true,
            'on_upgrade' => true,
            'on_rename' => true,
            'on_delete' => false,
            'settings' => [
                'provider' => 'r2',
                'endpoint' => 'https://account.r2.cloudflarestorage.com',
                'bucket' => 'my-library',
                'access_key' => 'access-key',
                'secret_key' => fake()->sha256(),
            ],
        ];
    }
}
