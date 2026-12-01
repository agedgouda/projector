<?php

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\Adapters\FathomAdapter;
use App\Services\TranscriptWebhooks\StandardWebhooksVerifier;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Request;

/*
| No database: these exercise signature verification and payload mapping only. Secrets are
| generated per test, never fixed.
*/

/**
 * @param  array<string, mixed>  $payload
 * @return array{0: Request, 1: string}
 */
function signedFathomRequest(array $payload, ?string $secret = null, ?int $timestamp = null): array
{
    $secret ??= 'whsec_'.base64_encode(random_bytes(24));
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $id = 'msg_'.bin2hex(random_bytes(8));
    $timestamp = (string) ($timestamp ?? time());
    $key = base64_decode(substr($secret, 6));

    $request = Request::create('/', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $id,
        'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.StandardWebhooksVerifier::sign($key, $id, $timestamp, $body),
    ], content: $body);

    return [$request, $secret];
}

/**
 * @return array<string, mixed>
 */
function fathomMeetingPayload(array $overrides = []): array
{
    return array_merge([
        'recording_id' => 123456,
        'title' => 'Fallback title',
        'meeting_title' => 'Weekly sync',
        'recording_start_time' => '2026-11-20T15:00:00Z',
        'transcript' => [
            ['speaker' => ['display_name' => 'Alice'], 'text' => 'Hello everyone.', 'timestamp' => '00:00:01'],
            ['speaker' => ['display_name' => 'Bob'], 'text' => 'Hi Alice.', 'timestamp' => '00:00:04'],
        ],
        'default_summary' => ['template_name' => 'General', 'markdown_formatted' => "## Summary\n\n- Shipped the beta"],
    ], $overrides);
}

function fathomConnection(string $secret): TranscriptConnection
{
    return new TranscriptConnection(['signing_secret' => $secret]);
}

it('accepts a correctly signed delivery', function () {
    [$request, $secret] = signedFathomRequest(fathomMeetingPayload());

    expect(app(FathomAdapter::class)->verify($request, fathomConnection($secret)))->toBeTrue();
});

it('rejects a delivery signed with a different secret', function () {
    [$request] = signedFathomRequest(fathomMeetingPayload());
    $otherSecret = 'whsec_'.base64_encode(random_bytes(24));

    expect(app(FathomAdapter::class)->verify($request, fathomConnection($otherSecret)))->toBeFalse();
});

it('rejects a delivery whose body was changed after signing', function () {
    [$request, $secret] = signedFathomRequest(fathomMeetingPayload());

    $tampered = Request::create('/', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $request->header('webhook-id'),
        'HTTP_WEBHOOK_TIMESTAMP' => $request->header('webhook-timestamp'),
        'HTTP_WEBHOOK_SIGNATURE' => $request->header('webhook-signature'),
    ], content: json_encode(fathomMeetingPayload(['meeting_title' => 'Changed'])));

    expect(app(FathomAdapter::class)->verify($tampered, fathomConnection($secret)))->toBeFalse();
});

it('rejects a delivery older than the replay window', function () {
    [$request, $secret] = signedFathomRequest(fathomMeetingPayload(), timestamp: time() - StandardWebhooksVerifier::TOLERANCE_SECONDS - 60);

    expect(app(FathomAdapter::class)->verify($request, fathomConnection($secret)))->toBeFalse();
});

it('rejects a delivery with no signature headers', function () {
    $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(fathomMeetingPayload()));
    $secret = 'whsec_'.base64_encode(random_bytes(24));

    expect(app(FathomAdapter::class)->verify($request, fathomConnection($secret)))->toBeFalse();
});

it('accepts any matching v1 signature among several', function () {
    [$request, $secret] = signedFathomRequest(fathomMeetingPayload());
    $request->headers->set('webhook-signature', 'v1,bm90LWl0 '.$request->header('webhook-signature'));

    expect(app(FathomAdapter::class)->verify($request, fathomConnection($secret)))->toBeTrue();
});

it('parses the recording id and prefers the calendar title', function () {
    [$request] = signedFathomRequest(fathomMeetingPayload());

    $event = app(FathomAdapter::class)->parse($request, new TranscriptConnection);

    expect($event)->not->toBeNull()
        ->and($event->externalId)->toBe('123456')
        ->and($event->title)->toBe('Weekly sync');
});

it('falls back to the recording title when there is no calendar title', function () {
    [$request] = signedFathomRequest(fathomMeetingPayload(['meeting_title' => null]));

    expect(app(FathomAdapter::class)->parse($request, new TranscriptConnection)?->title)->toBe('Fallback title');
});

it('ignores a payload with no recording id', function () {
    [$request] = signedFathomRequest(['title' => 'No id']);

    expect(app(FathomAdapter::class)->parse($request, new TranscriptConnection))->toBeNull();
});

it('resolves the transcript as speaker lines when transcripts are preferred', function () {
    $event = new WebhookEvent('1', 'Weekly sync', fathomMeetingPayload());

    $meeting = app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Transcript);

    expect($meeting?->kind)->toBe(MeetingContentKind::Transcript)
        ->and($meeting?->content)->toBe("Alice: Hello everyone.\nBob: Hi Alice.")
        ->and($meeting?->title)->toBe('Weekly sync')
        ->and($meeting?->startedAt)->toBe('2026-11-20T15:00:00Z');
});

it('resolves the vendor notes when notes are preferred', function () {
    $event = new WebhookEvent('1', 'Weekly sync', fathomMeetingPayload());

    $meeting = app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Notes);

    expect($meeting?->kind)->toBe(MeetingContentKind::Notes)
        ->and($meeting?->content)->toBe("## Summary\n\n- Shipped the beta");
});

it('falls back to notes when a transcript is preferred but missing', function () {
    $event = new WebhookEvent('1', 'Weekly sync', fathomMeetingPayload(['transcript' => null]));

    $meeting = app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Transcript);

    expect($meeting?->kind)->toBe(MeetingContentKind::Notes);
});

it('falls back to the transcript when notes are preferred but missing', function () {
    $event = new WebhookEvent('1', 'Weekly sync', fathomMeetingPayload(['default_summary' => null]));

    $meeting = app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Notes);

    expect($meeting?->kind)->toBe(MeetingContentKind::Transcript);
});

it('skips empty transcript turns and keeps unnamed speakers as bare text', function () {
    $event = new WebhookEvent('1', null, fathomMeetingPayload([
        'transcript' => [
            ['speaker' => ['display_name' => ''], 'text' => 'Unnamed line.'],
            ['speaker' => ['display_name' => 'Bob'], 'text' => '   '],
            'not-a-turn',
        ],
    ]));

    $meeting = app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Transcript);

    expect($meeting?->content)->toBe('Unnamed line.')
        ->and($meeting?->title)->toBe('Fathom meeting');
});

it('resolves nothing when there is neither a transcript nor notes', function () {
    $event = new WebhookEvent('1', 'Weekly sync', fathomMeetingPayload(['transcript' => [], 'default_summary' => ['markdown_formatted' => '  ']]));

    expect(app(FathomAdapter::class)->resolve(new TranscriptConnection, $event, TranscriptContentPreference::Transcript))->toBeNull();
});
