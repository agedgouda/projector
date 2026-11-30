<?php

namespace App\Services\TranscriptWebhooks;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Fathom's external API (https://developers.fathom.ai), authenticated with the user's own API
 * key — only the webhook endpoints, since Fathom's webhook payload already carries the
 * transcript and summary, so nothing else is ever fetched.
 */
class FathomApiClient
{
    public const BASE_URL = 'https://api.fathom.ai/external/v1';

    /**
     * @return array{id: string, secret: string}
     *
     * @throws RequestException
     */
    public function createWebhook(string $apiKey, string $destinationUrl): array
    {
        $response = Http::withHeaders(['X-Api-Key' => $apiKey])
            ->acceptJson()
            ->post(self::BASE_URL.'/webhooks', [
                'destination_url' => $destinationUrl,
                'triggered_for' => ['my_recordings'],
                'include_transcript' => true,
                'include_summary' => true,
            ])
            ->throw();

        $id = $response->json('id');
        $secret = $response->json('secret');

        if ((! is_string($id) && ! is_int($id)) || ! is_string($secret) || $secret === '') {
            throw new \RuntimeException('Fathom did not return a webhook id and secret.');
        }

        return ['id' => (string) $id, 'secret' => $secret];
    }

    /**
     * @throws RequestException
     */
    public function deleteWebhook(string $apiKey, string $webhookId): void
    {
        Http::withHeaders(['X-Api-Key' => $apiKey])
            ->acceptJson()
            ->delete(self::BASE_URL.'/webhooks/'.rawurlencode($webhookId))
            ->throw();
    }
}
