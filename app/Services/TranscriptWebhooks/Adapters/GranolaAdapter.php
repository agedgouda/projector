<?php

namespace App\Services\TranscriptWebhooks\Adapters;

use App\Contracts\TranscriptWebhookAdapter;
use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\GranolaApiClient;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\StandardWebhooksVerifier;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Granola's webhook carries only a note id, so resolve() fetches the note. `note.generated` and
 * `note.access_granted` can both point at one note; the note id is the dedupe key, so it still
 * imports once.
 */
class GranolaAdapter implements TranscriptWebhookAdapter
{
    private const IMPORTED_EVENTS = ['note.generated', 'note.access_granted'];

    public function __construct(
        private readonly StandardWebhooksVerifier $verifier,
        private readonly GranolaApiClient $client,
    ) {}

    public function verify(Request $request, TranscriptConnection $connection): bool
    {
        return $this->verifier->verify($request, $connection->signing_secret);
    }

    public function parse(Request $request): ?WebhookEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $noteId = $payload['note_id'] ?? null;

        if (! in_array($payload['event_type'] ?? null, self::IMPORTED_EVENTS, true)
            || ! is_string($noteId)
            || preg_match('/^not_[A-Za-z0-9]{1,64}$/D', $noteId) !== 1) {
            return null;
        }

        return new WebhookEvent($noteId, null, $payload);
    }

    public function resolve(TranscriptConnection $connection, WebhookEvent $event, TranscriptContentPreference $preference): ?IncomingMeeting
    {
        if ($connection->api_key === null) {
            throw new RuntimeException('This Granola connection has no API key. Disconnect it and connect again.');
        }

        try {
            return $this->fetchMeeting($connection->api_key, $event->externalId, $preference);
        } catch (ConnectionException) {
            throw new MeetingNotReadyException("Granola couldn't be reached.");
        } catch (RequestException $e) {
            throw $this->fetchFailure($e->response->status());
        }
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
            Log::warning('Failed to delete Granola webhook on disconnect', [
                'transcript_connection_id' => $connection->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function fetchMeeting(string $apiKey, string $noteId, TranscriptContentPreference $preference): ?IncomingMeeting
    {
        if ($preference === TranscriptContentPreference::Notes) {
            $note = $this->client->getNote($apiKey, $noteId, includeTranscript: false);

            if (($notes = $this->notesMarkdown($note)) !== null) {
                return $this->meeting(MeetingContentKind::Notes, $note, $notes);
            }
        }

        [$note, $turns] = $this->noteWithTranscript($apiKey, $noteId);

        if (($transcript = $this->transcriptText($note, $turns)) !== null) {
            return $this->meeting(MeetingContentKind::Transcript, $note, $transcript);
        }

        $notes = $this->notesMarkdown($note);

        return $notes !== null ? $this->meeting(MeetingContentKind::Notes, $note, $notes) : null;
    }

    /**
     * Granola answers 413 when a transcript is too large to include with its note; the note and
     * the paged transcript are then fetched separately.
     *
     * @return array{0: array<array-key, mixed>, 1: mixed}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function noteWithTranscript(string $apiKey, string $noteId): array
    {
        try {
            $note = $this->client->getNote($apiKey, $noteId, includeTranscript: true);

            return [$note, $note['transcript'] ?? null];
        } catch (RequestException $e) {
            if ($e->response->status() !== 413) {
                throw $e;
            }
        }

        return [
            $this->client->getNote($apiKey, $noteId, includeTranscript: false),
            $this->client->getTranscript($apiKey, $noteId),
        ];
    }

    /**
     * A 404 is retried because a note isn't readable until its first summary exists.
     */
    private function fetchFailure(int $status): RuntimeException
    {
        return match (true) {
            $status === 404 => new MeetingNotReadyException("Granola says this note isn't available to the connected API key."),
            $status === 429 => new MeetingNotReadyException('Granola is limiting requests.'),
            $status >= 500 => new MeetingNotReadyException("Granola couldn't be reached."),
            in_array($status, [401, 403], true) => new RuntimeException('Granola no longer accepts this API key. Disconnect it and connect again.'),
            default => new RuntimeException("Granola refused to return this note (HTTP {$status})."),
        };
    }

    /**
     * @param  array<array-key, mixed>  $note
     */
    private function meeting(MeetingContentKind $kind, array $note, string $content): IncomingMeeting
    {
        $event = is_array($note['calendar_event'] ?? null) ? $note['calendar_event'] : [];

        return new IncomingMeeting(
            $kind,
            $this->text($note['title'] ?? null) ?? $this->text($event['event_title'] ?? null) ?? 'Granola meeting',
            $content,
            $this->text($event['scheduled_start_time'] ?? null) ?? $this->text($note['created_at'] ?? null),
        );
    }

    /**
     * @param  array<array-key, mixed>  $note
     */
    private function transcriptText(array $note, mixed $turns): ?string
    {
        if (! is_array($turns)) {
            return null;
        }

        $owner = is_array($note['owner'] ?? null) ? $this->text($note['owner']['name'] ?? null) : null;
        $lines = [];

        foreach ($turns as $turn) {
            $text = is_array($turn) ? $this->text($turn['text'] ?? null) : null;

            if ($text === null) {
                continue;
            }

            $speaker = $this->speakerName($turn['speaker'] ?? null, $owner);

            $lines[] = $speaker !== null ? "{$speaker}: {$text}" : $text;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * Granola only sometimes knows who spoke: a resolved name, else whether it was the note's
     * owner, else a label like "Speaker A" on phone and watch recordings.
     */
    private function speakerName(mixed $speaker, ?string $owner): ?string
    {
        if (! is_array($speaker)) {
            return null;
        }

        return $this->text($speaker['name'] ?? null)
            ?? match ($speaker['attribution'] ?? null) {
                'me' => $owner ?? 'Me',
                'them' => $this->text($speaker['diarization_label'] ?? null) ?? 'Them',
                default => $this->text($speaker['diarization_label'] ?? null),
            };
    }

    /**
     * @param  array<array-key, mixed>  $note
     */
    private function notesMarkdown(array $note): ?string
    {
        return $this->text($note['summary_markdown'] ?? null) ?? $this->text($note['summary_text'] ?? null);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
