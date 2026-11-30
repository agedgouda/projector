<?php

namespace App\Services\Vectors;

use App\Contracts\VectorDriver;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OllamaDriver implements VectorDriver
{
    public function getEmbedding(string $text): array
    {
        /** @var string|null $host */
        $host = config('services.ollama.embed_host') ?? config('services.ollama.host');

        try {
            $response = Http::post("{$host}/api/embeddings", [
                'model' => config()->string('services.ollama.embedding_model'),
                'prompt' => $text,
            ]);

            if ($response->failed()) {
                throw new Exception('Ollama API Error: '.$response->body());
            }

            return $response->json('embedding');
        } catch (Exception $e) {
            Log::error('Ollama Vector Generation Failed: '.$e->getMessage());
            throw $e;
        }
    }
}
