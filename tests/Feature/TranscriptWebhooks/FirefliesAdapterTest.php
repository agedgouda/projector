<?php

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\Adapters\FirefliesAdapter;
use App\Services\TranscriptWebhooks\FirefliesApiClient;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
| No database: these exercise verification, parsing, fetching and mapping only. Secrets and keys
| are generated per test, never fixed.
*/

beforeEach(function () {
    Http::preventStrayRequests();
});

const FIREFLIES_MEETING_ID = '01M48P0J698KJ3J0P0Q3686J31';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function firefliesMeeting(array $overrides = []): array
{
    return ['data' => ['transcript' => array_merge([
        'title' => 'Design review',
        'date' => 1791465987000,
        'dateString' => '2026-11-20T15:00:00.000Z',
        'sentences' => [
            ['speaker_name' => 'Alice', 'text' => 'Shall we start?', 'raw_text' => 'shall we start'],
            ['speaker_name' => null, 'text' => 'Yes.', 'raw_text' => 'yes'],
        ],
        'summary' => ['overview' => 'Approved the mockups.', 'short_summary' => null, 'notes' => null, 'shorthand_bullet' => null, 'action_items' => "Alice\nSend the files"],
        'meeting_info' => ['summary_status' => 'processed'],
    ], $overrides)]];
}

/**
 * @param  array<string, mixed>  $payload
 */
function firefliesRequest(array $payload, ?string $signature = null): Request
{
    return Request::create('/', 'POST', server: array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE' => $signature,
    ]), content: json_encode($payload, JSON_THROW_ON_ERROR));
}

function firefliesConnection(TranscriptContentPreference $preference = TranscriptContentPreference::Transcript): TranscriptConnection
{
    return new TranscriptConnection([
        'signing_secret' => Str::random(32),
        'api_key' => Str::random(32),
        'content_preference' => $preference,
    ]);
}

function resolveFireflies(TranscriptContentPreference $preference = TranscriptContentPreference::Transcript, ?TranscriptConnection $connection = null): ?IncomingMeeting
{
    return app(FirefliesAdapter::class)->resolve($connection ?? firefliesConnection(), new WebhookEvent(FIREFLIES_MEETING_ID, null, []), $preference);
}

it('verifies the signature over the raw body', function () {
    $connection = firefliesConnection();
    $payload = ['event' => 'meeting.transcribed', 'meeting_id' => FIREFLIES_MEETING_ID];
    $signature = FirefliesAdapter::sign($connection->signing_secret, json_encode($payload, JSON_THROW_ON_ERROR));
    $adapter = app(FirefliesAdapter::class);

    expect($signature)->toStartWith('sha256=')
        ->and($adapter->verify(firefliesRequest($payload, $signature), $connection))->toBeTrue()
        ->and($adapter->verify(firefliesRequest([...$payload, 'x' => 1], $signature), $connection))->toBeFalse()
        ->and($adapter->verify(firefliesRequest($payload, $signature), firefliesConnection()))->toBeFalse()
        ->and($adapter->verify(firefliesRequest($payload), $connection))->toBeFalse();
});

it('takes either event for a transcript, and waits for the summary when notes are wanted', function (TranscriptContentPreference $preference, string $event, bool $handled) {
    $parsed = app(FirefliesAdapter::class)->parse(firefliesRequest(['event' => $event, 'meeting_id' => FIREFLIES_MEETING_ID]), firefliesConnection($preference));

    expect($parsed?->externalId)->toBe($handled ? FIREFLIES_MEETING_ID : null);
})->with([
    [TranscriptContentPreference::Transcript, 'meeting.transcribed', true],
    [TranscriptContentPreference::Transcript, 'meeting.summarized', true],
    [TranscriptContentPreference::Notes, 'meeting.transcribed', false],
    [TranscriptContentPreference::Notes, 'meeting.summarized', true],
    [TranscriptContentPreference::Both, 'meeting.transcribed', false],
    [TranscriptContentPreference::Both, 'meeting.summarized', true],
]);

it('ignores other events and malformed meeting ids', function (array $payload) {
    expect(app(FirefliesAdapter::class)->parse(firefliesRequest($payload), firefliesConnection()))->toBeNull();
})->with([
    'bot joined' => [['event' => 'meeting.bot_joined', 'meeting_id' => FIREFLIES_MEETING_ID]],
    'no event' => [['meeting_id' => FIREFLIES_MEETING_ID]],
    'no meeting id' => [['event' => 'meeting.transcribed']],
    'bad characters' => [['event' => 'meeting.transcribed', 'meeting_id' => 'a/../b']],
    'trailing newline' => [['event' => 'meeting.transcribed', 'meeting_id' => FIREFLIES_MEETING_ID."\n"]],
]);

it('fetches the transcript with the stored key', function () {
    Http::fake(['*' => Http::response(firefliesMeeting())]);
    $connection = firefliesConnection();

    $meeting = resolveFireflies(connection: $connection);

    expect($meeting?->kind)->toBe(MeetingContentKind::Transcript)
        ->and($meeting->title)->toBe('Design review')
        ->and($meeting->content)->toBe("Alice: Shall we start?\nYes.")
        ->and($meeting->startedAt)->toBe('2026-11-20T15:00:00.000Z')
        ->and($meeting->notes)->toBeNull();

    Http::assertSent(fn (HttpRequest $request) => $request->url() === FirefliesApiClient::URL
        && $request['variables'] === ['transcriptId' => FIREFLIES_MEETING_ID]
        && $request->hasHeader('Authorization', 'Bearer '.$connection->api_key));
});

it('builds notes from the summary, keeping its line breaks', function () {
    Http::fake(['*' => Http::response(firefliesMeeting())]);

    $meeting = resolveFireflies(TranscriptContentPreference::Notes);

    expect($meeting?->kind)->toBe(MeetingContentKind::Notes)
        ->and($meeting->content)->toBe("## Overview\n\nApproved the mockups.\n\n## Action Items\n\nAlice  \nSend the files");
});

it('returns the transcript with its notes when both are wanted', function () {
    Http::fake(['*' => Http::response(firefliesMeeting())]);

    $meeting = resolveFireflies(TranscriptContentPreference::Both);

    expect($meeting?->kind)->toBe(MeetingContentKind::Transcript)
        ->and($meeting->notes)->toContain('Approved the mockups.');
});

it('falls back to whichever content exists', function () {
    Http::fake(['*' => Http::sequence()
        ->push(firefliesMeeting(['sentences' => null]))
        ->push(firefliesMeeting(['summary' => null]))
        ->push(firefliesMeeting(['sentences' => [], 'summary' => null]))]);

    expect(resolveFireflies()?->kind)->toBe(MeetingContentKind::Notes)
        ->and(resolveFireflies(TranscriptContentPreference::Notes)?->kind)->toBe(MeetingContentKind::Transcript)
        ->and(resolveFireflies())->toBeNull();
});

it('uses the millisecond date when there is no date string', function () {
    Http::fake(['*' => Http::response(firefliesMeeting(['dateString' => null, 'date' => 1700000000000]))]);

    expect(resolveFireflies()?->startedAt)->toBe('2023-11-14T22:13:20Z');
});

it('waits for a summary that is still processing only when notes are wanted', function () {
    Http::fake(['*' => Http::response(firefliesMeeting(['summary' => null, 'meeting_info' => ['summary_status' => 'processing']]))]);

    expect(resolveFireflies()?->kind)->toBe(MeetingContentKind::Transcript)
        ->and(fn () => resolveFireflies(TranscriptContentPreference::Notes))->toThrow(MeetingNotReadyException::class);
});

it('asks to be retried when the meeting may be available later', function (array $body, int $status) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn () => resolveFireflies())->toThrow(MeetingNotReadyException::class);
})->with([
    'not found in a 200' => [['errors' => [['code' => 'object_not_found', 'extensions' => ['status' => 404]]]], 200],
    'not found without a status' => [['errors' => [['code' => 'object_not_found']]], 200],
    'rate limited' => [['errors' => [['code' => 'too_many_requests', 'extensions' => ['status' => 429]]]], 429],
    'server error' => [['errors' => [['code' => 'invariant_violation', 'extensions' => ['status' => 500]]]], 200],
    'plain server error' => [[], 503],
    'null transcript' => [['data' => ['transcript' => null]], 200],
]);

it('asks to be retried when fireflies cannot be reached', function () {
    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => resolveFireflies())->toThrow(MeetingNotReadyException::class);
});

it('fails for good when retrying cannot help', function (array $body, int $status, string $message) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn () => resolveFireflies())->toThrow(
        fn (RuntimeException $e) => expect($e)->not->toBeInstanceOf(MeetingNotReadyException::class)
            ->and($e->getMessage())->toContain($message),
    );
})->with([
    'rejected key in a 200' => [['errors' => [['code' => 'auth_failed']]], 200, 'no longer accepts this API key'],
    'rejected key' => [[], 401, 'no longer accepts this API key'],
    'forbidden' => [['errors' => [['code' => 'forbidden', 'extensions' => ['status' => 403]]]], 200, "doesn't let this API key"],
    'bad query' => [['errors' => [['message' => 'Cannot query field']]], 200, 'HTTP 400'],
]);

it('checks the key and generates a secret when connecting', function () {
    Http::fake(['*' => Http::response(['data' => ['user' => ['user_id' => 'u1']]])]);

    $webhook = app(FirefliesAdapter::class)->register(Str::random(32), 'https://example.com/hook');

    expect($webhook['id'])->toBeNull()
        ->and(strlen($webhook['secret']))->toBe(32);
});

it('does not connect with a key fireflies rejects', function () {
    Http::fake(['*' => Http::response(['errors' => [['code' => 'auth_failed']]])]);

    expect(fn () => app(FirefliesAdapter::class)->register(Str::random(32), 'https://example.com/hook'))
        ->toThrow(fn (RequestException $e) => expect($e->response->status())->toBe(401));
});
