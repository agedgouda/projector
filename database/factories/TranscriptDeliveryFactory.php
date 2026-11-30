<?php

namespace Database\Factories;

use App\Enums\TranscriptDeliveryStatus;
use App\Models\TranscriptConnection;
use App\Models\TranscriptDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranscriptDelivery>
 */
class TranscriptDeliveryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transcript_connection_id' => TranscriptConnection::factory(),
            'external_id' => (string) $this->faker->unique()->numberBetween(1000, 999999),
            'title' => $this->faker->sentence(3),
            'status' => TranscriptDeliveryStatus::Received,
        ];
    }
}
