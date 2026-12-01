<?php

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\Adapters\GranolaAdapter;
use App\Services\TranscriptWebhooks\GranolaApiClient;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\StandardWebhooksVerifier;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/*
| No database: these exercise parsing, fetching and mapping only. Secrets and keys are generated
| per test, never fixed.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
});

const GRANOLA_NOTE_ID = 'not_AbCdEfGhIjKlMn';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function granolaNote(array $overrides = []): array
{
    return array_merge([
        'id' => GRANOLA_NOTE_ID,
        'title' => 'Design review',
        'owner' => ['name' => 'Alice', 'email' => 'alice@example.com'],
        'created_at' => '2026-11-20T15:30:00Z',
        'calendar_event' => ['event_title' => 'Calendar title', 'scheduled_start_time' => '2026-11-20T15:00:00Z'],
        'summary_text' => 'Plain summary',
        'summary_markdown' => "## Summary\n\n- Approved the mockups",
        'transcript' => [
            ['speaker' => ['source' => 'microphone', 'attribution' => 'me'], 'text' => 'Shall we start?'],
            ['speaker' => ['source' => 'speaker', 'attribution' => 'them'], 'text' => 'Yes.'],
        ],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 */
function granolaRequest(array $payload): Request
{
    return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
}

function granolaConnection(): TranscriptConnection
{
    return new TranscriptConnection([
        'signing_secret' => 'whsec_'.base64_encode(random_bytes(24)),
        'api_key' => Str::random(32),
        'vendor_webhook_id' => 'whe_AbCdEfGhIjKlMn',
    ]);
}

function resolveGranola(TranscriptContentPreference $preference = TranscriptContentPreference::Transcript, ?TranscriptConnection $connection = null): ?IncomingMeeting
{
    return app(GranolaAdapter::class)->resolve($connection ?? granolaConnection(), new WebhookEvent(GRANOLA_NOTE_ID, null, []), $preference);
}

it('verifies the standard webhooks signature', function () {
    $connection = granolaConnection();
    $body = json_encode(['event_type' => 'note.generated', 'note_id' => GRANOLA_NOTE_ID], JSON_THROW_ON_ERROR);
    $timestamp = (string) time();
    $server = [
        'HTTP_WEBHOOK_ID' => 'evt_1',
        'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.StandardWebhooksVerifier::sign(base64_decode(substr($connection->signing_secret, 6)), 'evt_1', $timestamp, $body),
    ];
    $adapter = app(GranolaAdapter::class);

    expect($adapter->verify(Request::create('/', 'POST', server: $server, content: $body), $connection))->toBeTrue()
        ->and($adapter->verify(Request::create('/', 'POST', server: $server, content: $body.' '), $connection))->toBeFalse();
});

it('uses the note id for events that announce a note', function (string $type) {
    $event = app(GranolaAdapter::class)->parse(granolaRequest(['event_id' => 'evt_1', 'event_type' => $type, 'note_id' => GRANOLA_NOTE_ID]), granolaConnection());

    expect($event?->externalId)->toBe(GRANOLA_NOTE_ID);
})->with(['note.generated', 'note.access_granted']);

it('ignores other events and malformed note ids', function (array $payload) {
    expect(app(GranolaAdapter::class)->parse(granolaRequest($payload), granolaConnection()))->toBeNull();
})->with([
    'edited note' => [['event_type' => 'note.edited', 'note_id' => GRANOLA_NOTE_ID]],
    'no event type' => [['note_id' => GRANOLA_NOTE_ID]],
    'no note id' => [['event_type' => 'note.generated']],
    'path in note id' => [['event_type' => 'note.generated', 'note_id' => 'not_a/../../webhook-endpoints']],
    'trailing newline' => [['event_type' => 'note.generated', 'note_id' => GRANOLA_NOTE_ID."\n"]],
]);

it('fetches the transcript with the stored key', function () {
    Http::fake(['*' => Http::response(granolaNote())]);
    $connection = granolaConnection();

    $meeting = resolveGranola(connection: $connection);

    expect($meeting?->kind)->toBe(MeetingContentKind::Transcript)
        ->and($meeting->title)->toBe('Design review')
        ->and($meeting->content)->toBe("Alice: Shall we start?\nThem: Yes.")
        ->and($meeting->startedAt)->toBe('2026-11-20T15:00:00Z');

    Http::assertSent(fn (HttpRequest $request) => $request->url() === GranolaApiClient::BASE_URL.'/notes/'.GRANOLA_NOTE_ID.'?include=transcript'
        && $request->hasHeader('Authorization', 'Bearer '.$connection->api_key));
});

it('labels speakers with the best name available', function (array $speaker, string $expected) {
    Http::fake(['*' => Http::response(granolaNote(['transcript' => [['speaker' => $speaker, 'text' => 'Hi.']]]))]);

    expect(resolveGranola()?->content)->toBe($expected);
})->with([
    'resolved name' => [['source' => 'speaker', 'attribution' => 'them', 'name' => 'Bob'], 'Bob: Hi.'],
    'diarized them' => [['source' => 'microphone', 'attribution' => 'them', 'diarization_label' => 'Speaker B'], 'Speaker B: Hi.'],
    'diarized only' => [['source' => 'microphone', 'diarization_label' => 'Speaker A'], 'Speaker A: Hi.'],
    'unknown' => [['source' => 'microphone'], 'Hi.'],
]);

it('imports the summary without fetching the transcript when notes are preferred', function () {
    Http::fake(['*' => Http::response(granolaNote(['transcript' => null]))]);

    $meeting = resolveGranola(TranscriptContentPreference::Notes);

    expect($meeting?->kind)->toBe(MeetingContentKind::Notes)
        ->and($meeting->content)->toContain('Approved the mockups');

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request) => ! str_contains($request->url(), 'include='));
});

it('falls back to the transcript when notes are preferred but missing', function () {
    Http::fake(['*' => Http::response(granolaNote(['summary_markdown' => null, 'summary_text' => '']))]);

    expect(resolveGranola(TranscriptContentPreference::Notes)?->kind)->toBe(MeetingContentKind::Transcript);
});

it('falls back to the summary when transcript access is turned off', function () {
    Http::fake(['*' => Http::response(granolaNote(['transcript' => null, 'summary_markdown' => null]))]);

    $meeting = resolveGranola();

    expect($meeting?->kind)->toBe(MeetingContentKind::Notes)
        ->and($meeting->content)->toBe('Plain summary');
});

it('returns nothing when the note is empty', function () {
    Http::fake(['*' => Http::response(granolaNote(['transcript' => [], 'summary_markdown' => null, 'summary_text' => '']))]);

    expect(resolveGranola())->toBeNull();
});

it('pages the transcript when it is too large to include', function () {
    Http::fake(function (HttpRequest $request) {
        return match (true) {
            str_contains($request->url(), '/transcript') && str_contains($request->url(), 'cursor=next') => Http::response([
                'transcript' => [['speaker' => ['name' => 'Bob'], 'text' => 'Second page.']], 'hasMore' => false, 'cursor' => null,
            ]),
            str_contains($request->url(), '/transcript') => Http::response([
                'transcript' => [['speaker' => ['attribution' => 'me'], 'text' => 'First page.']], 'hasMore' => true, 'cursor' => 'next',
            ]),
            str_contains($request->url(), 'include=transcript') => Http::response(['code' => 'TRANSCRIPT_TOO_LARGE'], 413),
            default => Http::response(granolaNote(['transcript' => null])),
        };
    });

    expect(resolveGranola()?->content)->toBe("Alice: First page.\nBob: Second page.");
    Http::assertSentCount(4);
});

it('asks to be retried when the note may be available later', function (int $status) {
    Http::fake(['*' => Http::response(['code' => 'X'], $status)]);

    expect(fn () => resolveGranola())->toThrow(MeetingNotReadyException::class);
})->with([404, 429, 500, 503]);

it('asks to be retried when granola cannot be reached', function () {
    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => resolveGranola())->toThrow(MeetingNotReadyException::class);
});

it('fails for good when the key is rejected', function () {
    Http::fake(['*' => Http::response(['code' => 'INVALID_API_KEY'], 401)]);

    expect(fn () => resolveGranola())->toThrow(
        fn (RuntimeException $e) => expect($e)->not->toBeInstanceOf(MeetingNotReadyException::class)
            ->and($e->getMessage())->toContain('no longer accepts this API key'),
    );
});

it('registers a webhook for personal notes only', function () {
    $secret = 'whsec_'.base64_encode(random_bytes(24));
    Http::fake(['*' => Http::response(['id' => 'whe_AbCdEfGhIjKlMn', 'signing_secret' => $secret], 201)]);

    expect(app(GranolaAdapter::class)->register(Str::random(32), 'https://example.com/hook'))
        ->toBe(['id' => 'whe_AbCdEfGhIjKlMn', 'secret' => $secret]);

    Http::assertSent(fn (HttpRequest $request) => $request->url() === GranolaApiClient::BASE_URL.'/webhook-endpoints'
        && $request['url'] === 'https://example.com/hook'
        && $request['scopes'] === ['personal']
        && $request['events'] === ['note.generated', 'note.access_granted']);
});

it('unregisters its webhook and survives a vendor failure', function (int $status) {
    Http::fake(['*' => Http::response([], $status)]);

    app(GranolaAdapter::class)->unregister(granolaConnection());

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE'
        && $request->url() === GranolaApiClient::BASE_URL.'/webhook-endpoints/whe_AbCdEfGhIjKlMn');
})->with([200, 500]);
