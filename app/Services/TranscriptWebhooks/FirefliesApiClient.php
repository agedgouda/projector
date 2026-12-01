<?php

namespace App\Services\TranscriptWebhooks;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Fireflies' GraphQL API (https://docs.fireflies.ai), authenticated with the user's own API key.
 */
class FirefliesApiClient
{
    public const URL = 'https://api.fireflies.ai/graphql';

    private const OWNER_QUERY = 'query { user { user_id } }';

    private const TRANSCRIPT_QUERY = <<<'GRAPHQL'
        query Transcript($transcriptId: String!) {
            transcript(id: $transcriptId) {
                title
                date
                dateString
                sentences { speaker_name text raw_text }
                summary { overview short_summary notes shorthand_bullet action_items }
                meeting_info { summary_status }
            }
        }
        GRAPHQL;

    /**
     * Throws unless Fireflies accepts the key: without an id, `user` is the key's own owner.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function checkKey(string $apiKey): void
    {
        $data = $this->query($apiKey, self::OWNER_QUERY);

        if (! is_array($data['user'] ?? null)) {
            throw new RuntimeException('Fireflies did not return the owner of the API key.');
        }
    }

    /**
     * @return array<array-key, mixed>|null
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getTranscript(string $apiKey, string $meetingId): ?array
    {
        $transcript = $this->query($apiKey, self::TRANSCRIPT_QUERY, ['transcriptId' => $meetingId])['transcript'] ?? null;

        return is_array($transcript) ? $transcript : null;
    }

    /**
     * @param  array<string, string>  $variables
     * @return array<array-key, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function query(string $apiKey, string $query, array $variables = []): array
    {
        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(30)
            ->post(self::URL, array_filter(['query' => $query, 'variables' => $variables]));

        $error = $response->json('errors.0');

        if (is_array($error)) {
            throw $this->graphQlFailure($response, $error);
        }

        $data = $response->throw()->json('data');

        return is_array($data) ? $data : [];
    }

    /**
     * GraphQL may report an error in a 200 response, with the real status inside the body. It's
     * rethrown as the HTTP failure it stands for, so callers handle every vendor the same way.
     *
     * @param  array<array-key, mixed>  $error
     */
    private function graphQlFailure(Response $response, array $error): RequestException
    {
        $extensions = is_array($error['extensions'] ?? null) ? $error['extensions'] : [];
        $code = $error['code'] ?? $extensions['code'] ?? null;
        $status = $extensions['status'] ?? null;

        $status = match (true) {
            $code === 'auth_failed' => 401,
            is_int($status) && $status >= 400 && $status <= 599 => $status,
            $response->failed() => $response->status(),
            $code === 'object_not_found' => 404,
            $code === 'too_many_requests' => 429,
            in_array($code, ['forbidden', 'paid_required'], true) => 403,
            default => 400,
        };

        return new RequestException(new Response(new PsrResponse($status, [], $response->body())));
    }
}
