<?php

namespace App\Services\TranscriptWebhooks;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Granola's public API (https://docs.granola.ai), authenticated with the user's own API key.
 */
class GranolaApiClient
{
    public const BASE_URL = 'https://public-api.granola.ai/v1';

    /**
     * Granola allows 5 requests per second sustained, so transcript pages are spaced out.
     */
    private const PAGE_DELAY_MILLISECONDS = 200;

    /**
     * Keeps a transcript fetch inside IngestWebhookTranscript's timeout.
     */
    private const MAX_PAGES = 100;

    /**
     * note.edited is left out on purpose: an edited summary isn't a new meeting. The personal
     * scope covers notes the key's owner created or was given, not every team note.
     *
     * @return array{id: string, secret: string}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function createWebhook(string $apiKey, string $destinationUrl): array
    {
        $response = $this->request($apiKey)
            ->post(self::BASE_URL.'/webhook-endpoints', [
                'url' => $destinationUrl,
                'scopes' => ['personal'],
                'events' => ['note.generated', 'note.access_granted'],
            ])
            ->throw();

        $id = $response->json('id');
        $secret = $response->json('signing_secret');

        if (! is_string($id) || $id === '' || ! is_string($secret) || $secret === '') {
            throw new RuntimeException('Granola did not return a webhook id and secret.');
        }

        return ['id' => $id, 'secret' => $secret];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function deleteWebhook(string $apiKey, string $webhookId): void
    {
        $this->request($apiKey)
            ->delete(self::BASE_URL.'/webhook-endpoints/'.rawurlencode($webhookId))
            ->throw();
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getNote(string $apiKey, string $noteId, bool $includeTranscript): array
    {
        $note = $this->request($apiKey)
            ->get(self::BASE_URL.'/notes/'.rawurlencode($noteId), $includeTranscript ? ['include' => 'transcript'] : [])
            ->throw()
            ->json();

        if (! is_array($note)) {
            throw new RuntimeException('Granola returned an unreadable note.');
        }

        return $note;
    }

    /**
     * Every turn of a transcript too large for getNote() to include.
     *
     * @return array<int, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getTranscript(string $apiKey, string $noteId): array
    {
        $turns = [];
        $cursor = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            if ($page > 0) {
                Sleep::for(self::PAGE_DELAY_MILLISECONDS)->milliseconds();
            }

            $response = $this->request($apiKey)
                ->get(self::BASE_URL.'/notes/'.rawurlencode($noteId).'/transcript', array_filter([
                    'page_size' => 100,
                    'cursor' => $cursor,
                ]))
                ->throw();

            $items = $response->json('transcript');

            if (is_array($items)) {
                array_push($turns, ...array_values($items));
            }

            $cursor = $response->json('cursor');

            if ($response->json('hasMore') !== true || ! is_string($cursor) || $cursor === '') {
                return $turns;
            }
        }

        throw new RuntimeException('The Granola transcript is too long to import.');
    }

    private function request(string $apiKey): PendingRequest
    {
        return Http::withToken($apiKey)->acceptJson()->timeout(15);
    }
}
