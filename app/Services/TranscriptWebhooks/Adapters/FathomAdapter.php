<?php

namespace App\Services\TranscriptWebhooks\Adapters;

use App\Contracts\TranscriptWebhookAdapter;
use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\FathomApiClient;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\StandardWebhooksVerifier;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fathom sends one webhook, "New meeting content ready", whose body is the whole Meeting
 * object — with `transcript` and `default_summary` filled in because register() asks for both —
 * so resolve() never calls back to Fathom. Fathom's payload has no event-type field to filter on.
 */
class FathomAdapter implements TranscriptWebhookAdapter
{
    public function __construct(
        private readonly StandardWebhooksVerifier $verifier,
        private readonly FathomApiClient $client,
    ) {}

    public function verify(Request $request, TranscriptConnection $connection): bool
    {
        return $this->verifier->verify($request, $connection->signing_secret);
    }

    public function parse(Request $request): ?WebhookEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $recordingId = $payload['recording_id'] ?? null;

        if (! is_int($recordingId) && ! (is_string($recordingId) && $recordingId !== '')) {
            return null;
        }

        return new WebhookEvent((string) $recordingId, $this->title($payload), $payload);
    }

    public function resolve(TranscriptConnection $connection, WebhookEvent $event, TranscriptContentPreference $preference): ?IncomingMeeting
    {
        $transcript = $this->transcriptText($event->payload);
        $notes = $this->notesMarkdown($event->payload);
        $title = $event->title ?? 'Fathom meeting';
        $startedAt = $this->startedAt($event->payload);

        $useNotes = $preference === TranscriptContentPreference::Notes
            ? $notes !== null
            : $transcript === null && $notes !== null;

        if ($useNotes) {
            return new IncomingMeeting(MeetingContentKind::Notes, $title, $notes, $startedAt);
        }

        if ($transcript !== null) {
            return new IncomingMeeting(MeetingContentKind::Transcript, $title, $transcript, $startedAt);
        }

        return null;
    }

    public function register(string $apiKey, string $destinationUrl): array
    {
        return $this->client->createWebhook($apiKey, $destinationUrl);
    }

    public function unregister(TranscriptConnection $connection): void
    {
        if ($connection->api_key === null || $connection->vendor_webhook_id === null) {
            return;
        }

        try {
            $this->client->deleteWebhook($connection->api_key, $connection->vendor_webhook_id);
        } catch (Throwable $e) {
            Log::warning('Failed to delete Fathom webhook on disconnect', [
                'transcript_connection_id' => $connection->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function title(array $payload): ?string
    {
        foreach (['meeting_title', 'title'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function startedAt(array $payload): ?string
    {
        foreach (['recording_start_time', 'scheduled_start_time', 'created_at'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Flattens Fathom's `transcript` array — `{speaker: {display_name}, text, timestamp}` per
     * turn — into the same plain `Speaker: text` lines the other meeting drivers produce.
     *
     * @param  array<string, mixed>  $payload
     */
    private function transcriptText(array $payload): ?string
    {
        $turns = $payload['transcript'] ?? null;

        if (! is_array($turns)) {
            return null;
        }

        $lines = [];

        foreach ($turns as $turn) {
            if (! is_array($turn)) {
                continue;
            }

            $text = is_string($turn['text'] ?? null) ? trim($turn['text']) : '';

            if ($text === '') {
                continue;
            }

            $speaker = is_array($turn['speaker'] ?? null) && is_string($turn['speaker']['display_name'] ?? null)
                ? trim($turn['speaker']['display_name'])
                : '';

            $lines[] = $speaker !== '' ? "{$speaker}: {$text}" : $text;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function notesMarkdown(array $payload): ?string
    {
        $summary = $payload['default_summary'] ?? null;

        if (! is_array($summary)) {
            return null;
        }

        $markdown = $summary['markdown_formatted'] ?? null;

        return is_string($markdown) && trim($markdown) !== '' ? trim($markdown) : null;
    }
}
