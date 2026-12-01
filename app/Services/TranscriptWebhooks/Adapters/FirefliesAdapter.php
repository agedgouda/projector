<?php

namespace App\Services\TranscriptWebhooks\Adapters;

use App\Contracts\TranscriptWebhookAdapter;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\FirefliesApiClient;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fireflies has no API for registering a webhook, so the user pastes Projector's URL and a
 * signing secret into its dashboard. Its webhook carries only a meeting id, so resolve() fetches
 * the meeting. Resends for a changed meeting (`reprocessed_at`) keep the same meeting id, so an
 * already imported meeting is never imported again or overwritten.
 */
class FirefliesAdapter implements TranscriptWebhookAdapter
{
    public function __construct(private readonly FirefliesApiClient $client) {}

    public function verify(Request $request, TranscriptConnection $connection): bool
    {
        $signature = $request->header('X-Hub-Signature');

        if (! is_string($signature) || $connection->signing_secret === '') {
            return false;
        }

        return hash_equals(self::sign($connection->signing_secret, $request->getContent()), $signature);
    }

    public static function sign(string $secret, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    /**
     * The transcript is ready first and the summary later, so a connection that wants notes
     * waits for the summary. One that wants only the transcript takes whichever event arrives.
     */
    public function parse(Request $request, TranscriptConnection $connection): ?WebhookEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $events = $connection->content_preference === TranscriptContentPreference::Transcript
            ? ['meeting.transcribed', 'meeting.summarized']
            : ['meeting.summarized'];

        $meetingId = $payload['meeting_id'] ?? null;

        if (! in_array($payload['event'] ?? null, $events, true)
            || ! is_string($meetingId)
            || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $meetingId) !== 1) {
            return null;
        }

        return new WebhookEvent($meetingId, null, $payload);
    }

    public function resolve(TranscriptConnection $connection, WebhookEvent $event, TranscriptContentPreference $preference): ?IncomingMeeting
    {
        if ($connection->api_key === null) {
            throw new RuntimeException('This Fireflies connection has no API key. Disconnect it and connect again.');
        }

        try {
            $meeting = $this->client->getTranscript($connection->api_key, $event->externalId);
        } catch (ConnectionException) {
            throw new MeetingNotReadyException("Fireflies couldn't be reached.");
        } catch (RequestException $e) {
            throw $this->fetchFailure($e->response->status());
        }

        if ($meeting === null) {
            throw new MeetingNotReadyException("Fireflies says this meeting isn't available to the connected API key.");
        }

        $notes = $this->notesMarkdown($meeting);

        if ($notes === null && $preference !== TranscriptContentPreference::Transcript && $this->summaryIsProcessing($meeting)) {
            throw new MeetingNotReadyException("Fireflies hasn't finished this meeting's summary.");
        }

        return IncomingMeeting::fromContent(
            $preference,
            $this->text($meeting['title'] ?? null) ?? 'Fireflies meeting',
            $this->transcriptText($meeting),
            $notes,
            $this->startedAt($meeting),
        );
    }

    /**
     * Checks the key and makes the secret the user pastes into Fireflies.
     */
    public function register(string $apiKey, string $destinationUrl): array
    {
        $this->client->checkKey($apiKey);

        return ['id' => null, 'secret' => Str::random(32)];
    }

    /**
     * Nothing to remove: the user deletes the webhook in Fireflies' dashboard, and until then its
     * deliveries get a 404.
     */
    public function unregister(TranscriptConnection $connection): void {}

    private function fetchFailure(int $status): RuntimeException
    {
        return match (true) {
            $status === 404 => new MeetingNotReadyException("Fireflies says this meeting isn't available to the connected API key."),
            $status === 429 => new MeetingNotReadyException('Fireflies is limiting requests.'),
            $status >= 500 => new MeetingNotReadyException("Fireflies couldn't be reached."),
            $status === 401 => new RuntimeException('Fireflies no longer accepts this API key. Disconnect it and connect again.'),
            $status === 403 => new RuntimeException("Fireflies doesn't let this API key read that meeting."),
            default => new RuntimeException("Fireflies refused to return this meeting (HTTP {$status})."),
        };
    }

    /**
     * @param  array<array-key, mixed>  $meeting
     */
    private function transcriptText(array $meeting): ?string
    {
        $sentences = $meeting['sentences'] ?? null;

        if (! is_array($sentences)) {
            return null;
        }

        $lines = [];

        foreach ($sentences as $sentence) {
            if (! is_array($sentence)) {
                continue;
            }

            $text = $this->text($sentence['text'] ?? null) ?? $this->text($sentence['raw_text'] ?? null);

            if ($text === null) {
                continue;
            }

            $speaker = $this->text($sentence['speaker_name'] ?? null);

            $lines[] = $speaker !== null ? "{$speaker}: {$text}" : $text;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * @param  array<array-key, mixed>  $meeting
     */
    private function notesMarkdown(array $meeting): ?string
    {
        $summary = is_array($meeting['summary'] ?? null) ? $meeting['summary'] : [];

        $sections = array_filter([
            'Overview' => $this->text($summary['overview'] ?? null) ?? $this->text($summary['short_summary'] ?? null),
            'Notes' => $this->text($summary['notes'] ?? null) ?? $this->text($summary['shorthand_bullet'] ?? null),
            'Action Items' => $this->text($summary['action_items'] ?? null),
        ]);

        if ($sections === []) {
            return null;
        }

        return collect($sections)
            ->map(fn (string $content, string $heading): string => "## {$heading}\n\n".$this->keepLineBreaks($content))
            ->implode("\n\n");
    }

    /**
     * Fireflies separates lines with single newlines, which Markdown would join into one line.
     */
    private function keepLineBreaks(string $content): string
    {
        return (string) preg_replace('/(?<!\n)\n(?!\n)/', "  \n", str_replace("\r\n", "\n", $content));
    }

    /**
     * @param  array<array-key, mixed>  $meeting
     */
    private function summaryIsProcessing(array $meeting): bool
    {
        $info = $meeting['meeting_info'] ?? null;

        return is_array($info) && ($info['summary_status'] ?? null) === 'processing';
    }

    /**
     * @param  array<array-key, mixed>  $meeting
     */
    private function startedAt(array $meeting): ?string
    {
        $date = $meeting['date'] ?? null;

        return $this->text($meeting['dateString'] ?? null)
            ?? (is_int($date) || is_float($date) ? CarbonImmutable::createFromTimestampMsUTC((int) $date)->toIso8601ZuluString() : null);
    }

    private function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = implode("\n", array_filter($value, is_string(...)));
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
