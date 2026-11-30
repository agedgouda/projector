<?php

namespace App\Services\Vectors;

use App\Contracts\VectorDriver;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiDriver implements VectorDriver
{
    /**
     * Matches the documents.embedding and org_documents.embedding columns.
     */
    private const DIMENSIONS = 1536;

    /**
     * Convert text into a vector using Gemini.
     *
     * @return array<int, float>
     */
    public function getEmbedding(string $text): array
    {
        /** @var string|null $apiKey */
        $apiKey = config('services.gemini.embed_key') ?? config('services.gemini.key');
        $model = config()->string('services.gemini.embed_model');
        $baseUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent";

        try {
            $response = Http::post("{$baseUrl}?key={$apiKey}", [
                'content' => [
                    'parts' => [
                        ['text' => $text],
                    ],
                ],
                'outputDimensionality' => self::DIMENSIONS,
            ]);

            if ($response->failed()) {
                throw new Exception('Gemini API Error: '.$response->body());
            }

            // Gemini returns the vector under 'values'
            /** @var array<int, float>|null $values */
            $values = $response->json('embedding.values');

            if (empty($values)) {
                throw new Exception('Gemini returned an empty embedding.');
            }

            return $values;

        } catch (Exception $e) {
            Log::error('Gemini Vector Generation Failed: '.$e->getMessage());
            throw $e;
        }
    }
}
