<?php

namespace Database\Factories;

use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptSource;
use App\Models\TranscriptConnection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TranscriptConnection>
 */
class TranscriptConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * organization_id and project_id have no sensible defaults (Project has no factory of its
     * own), so callers must always pass both explicitly. The signing secret and API key are
     * generated per instance, never fixed values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source' => TranscriptSource::Fathom,
            'token_hash' => TranscriptConnection::hashToken(Str::random(40)),
            'signing_secret' => 'whsec_'.base64_encode(random_bytes(24)),
            'api_key' => Str::random(32),
            'vendor_webhook_id' => (string) $this->faker->unique()->numberBetween(1000, 999999),
            'content_preference' => TranscriptContentPreference::Transcript,
        ];
    }
}
