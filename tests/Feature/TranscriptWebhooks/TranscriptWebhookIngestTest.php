<?php

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptDeliveryStatus;
use App\Enums\TranscriptSource;
use App\Jobs\ImportMeetingTranscript;
use App\Jobs\IngestWebhookTranscript;
use App\Jobs\ProcessDocumentAI;
use App\Models\Client;
use App\Models\Document;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TranscriptConnection;
use App\Models\TranscriptDelivery;
use App\Models\User;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\StandardWebhooksVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    setPermissionsTeamId(null);

    $this->org = Organization::create(['name' => 'Test Org']);
    $this->user = User::factory()->create();
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);
    setPermissionsTeamId($this->org->id);

    $this->client = Client::create([
        'organization_id' => $this->org->id,
        'company_name' => 'Test Client',
        'contact_name' => 'Jane Doe',
        'contact_phone' => '555-1234',
    ]);
    $this->project = Project::create(['name' => 'Test Project', 'client_id' => $this->client->id]);

    $this->token = Str::random(48);
    $this->secret = 'whsec_'.base64_encode(random_bytes(24));

    $this->connection = TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
        'token_hash' => TranscriptConnection::hashToken($this->token),
        'signing_secret' => $this->secret,
        'created_by_user_id' => $this->user->id,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ingestFathomPayload(array $overrides = []): array
{
    return array_merge([
        'recording_id' => 98765,
        'meeting_title' => 'Kickoff call',
        'recording_start_time' => '2026-11-20T15:00:00Z',
        'transcript' => [
            ['speaker' => ['display_name' => 'Alice'], 'text' => 'Welcome to the kickoff.', 'timestamp' => '00:00:01'],
            ['speaker' => ['display_name' => 'Bob'], 'text' => 'Glad to be here.', 'timestamp' => '00:00:05'],
        ],
        'default_summary' => ['markdown_formatted' => "## Notes\n\n- Agreed on scope"],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 */
function postSignedFathomWebhook($test, array $payload, ?string $token = null, ?string $secret = null, ?int $timestamp = null, string $source = 'fathom'): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $id = 'msg_'.bin2hex(random_bytes(8));
    $timestamp = (string) ($timestamp ?? time());
    $key = base64_decode(substr($secret ?? $test->secret, 6));

    return $test->call(
        'POST',
        route('api.v1.ingest.transcripts', ['source' => $source, 'token' => $token ?? $test->token]),
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_WEBHOOK_ID' => $id,
            'HTTP_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.StandardWebhooksVerifier::sign($key, $id, $timestamp, $body),
        ],
        content: $body,
    );
}

// ── Endpoint ────────────────────────────────────────────────────────────────

it('accepts a signed delivery, records it and queues the import', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload())->assertAccepted();

    $delivery = TranscriptDelivery::sole();

    expect($delivery->transcript_connection_id)->toBe($this->connection->id)
        ->and($delivery->external_id)->toBe('98765')
        ->and($delivery->title)->toBe('Kickoff call')
        ->and($delivery->status)->toBe(TranscriptDeliveryStatus::Received)
        ->and($this->connection->fresh()->last_received_at)->not->toBeNull();

    Queue::assertPushed(IngestWebhookTranscript::class, fn (IngestWebhookTranscript $job) => $job->delivery->is($delivery));
});

it('returns 404 for an unknown token', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload(), token: Str::random(48))->assertNotFound();

    expect(TranscriptDelivery::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns 404 for an unsupported source', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload(), source: 'not-a-notetaker')->assertNotFound();

    Queue::assertNothingPushed();
});

it('rejects a delivery signed with the wrong secret', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload(), secret: 'whsec_'.base64_encode(random_bytes(24)))->assertUnauthorized();

    expect(TranscriptDelivery::count())->toBe(0)
        ->and($this->connection->fresh()->last_received_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('rejects a replayed delivery outside the timestamp window', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload(), timestamp: time() - 3600)->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('imports a resent delivery for the same recording only once', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ingestFathomPayload())->assertAccepted();
    postSignedFathomWebhook($this, ingestFathomPayload())
        ->assertOk()
        ->assertJson(['status' => 'duplicate']);

    expect(TranscriptDelivery::count())->toBe(1);
    Queue::assertPushed(IngestWebhookTranscript::class, 1);
});

it('treats the same recording id on another connection as a separate delivery', function () {
    Queue::fake();

    $otherToken = Str::random(48);
    $otherSecret = 'whsec_'.base64_encode(random_bytes(24));
    TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
        'token_hash' => TranscriptConnection::hashToken($otherToken),
        'signing_secret' => $otherSecret,
    ]);

    postSignedFathomWebhook($this, ingestFathomPayload())->assertAccepted();
    postSignedFathomWebhook($this, ingestFathomPayload(), token: $otherToken, secret: $otherSecret)->assertAccepted();

    expect(TranscriptDelivery::count())->toBe(2);
});

it('ignores a payload without a recording id', function () {
    Queue::fake();

    postSignedFathomWebhook($this, ['title' => 'No recording'])
        ->assertOk()
        ->assertJson(['status' => 'ignored']);

    expect(TranscriptDelivery::count())->toBe(0);
    Queue::assertNothingPushed();
});

// ── Import job ──────────────────────────────────────────────────────────────

function runIngest(TranscriptConnection $connection, array $payload): TranscriptDelivery
{
    $delivery = TranscriptDelivery::factory()->create([
        'transcript_connection_id' => $connection->id,
        'external_id' => (string) $payload['recording_id'],
        'title' => $payload['meeting_title'] ?? null,
    ]);

    app()->call([new IngestWebhookTranscript($delivery, $payload), 'handle']);

    return $delivery->fresh();
}

it('imports a transcript as an intake through the existing transcript pipeline', function () {
    Queue::fake();

    $delivery = runIngest($this->connection, ingestFathomPayload());

    $intake = Document::where('project_id', $this->project->id)->where('type', config('workflow.intake_key'))->sole();

    expect($intake->name)->toBe('Kickoff call')
        ->and($intake->creator_id)->toBe($this->user->id)
        ->and($intake->metadata['import_source'])->toBe('fathom')
        ->and($intake->metadata['external_id'])->toBe('98765')
        ->and($intake->metadata['meeting_started_at'])->toBe('2026-11-20T15:00:00Z')
        ->and($delivery->status)->toBe(TranscriptDeliveryStatus::Imported)
        ->and($delivery->content_kind)->toBe(MeetingContentKind::Transcript)
        ->and($delivery->document_id)->not->toBeNull();

    Queue::assertPushed(ImportMeetingTranscript::class, fn (ImportMeetingTranscript $job) => $job->document->is($intake)
        && $job->content === "Alice: Welcome to the kickoff.\nBob: Glad to be here.");
});

it('imports the vendor notes as a finished meeting notes document when notes are preferred', function () {
    Queue::fake();

    $this->connection->update(['content_preference' => TranscriptContentPreference::Notes]);

    $delivery = runIngest($this->connection, ingestFathomPayload());

    $notes = Document::where('project_id', $this->project->id)->sole();

    expect($notes->type)->toBe(config('workflow.action_items_key'))
        ->and($notes->name)->toBe('Kickoff call')
        ->and($notes->content)->toContain('<h2>Notes</h2>')
        ->and($notes->content)->toContain('<li>Agreed on scope</li>')
        ->and($notes->processed_at)->not->toBeNull()
        ->and($notes->creator_id)->toBe($this->user->id)
        ->and($delivery->content_kind)->toBe(MeetingContentKind::Notes)
        ->and($delivery->document_id)->toBe($notes->id);

    Queue::assertNotPushed(ImportMeetingTranscript::class);
    Queue::assertNotPushed(ProcessDocumentAI::class);
});

it('falls back to the vendor notes when the transcript is missing', function () {
    Queue::fake();

    $delivery = runIngest($this->connection, ingestFathomPayload(['transcript' => null]));

    expect($delivery->content_kind)->toBe(MeetingContentKind::Notes)
        ->and(Document::where('project_id', $this->project->id)->sole()->type)->toBe(config('workflow.action_items_key'));
});

it('escapes raw html in vendor notes', function () {
    Queue::fake();

    $this->connection->update(['content_preference' => TranscriptContentPreference::Notes]);

    runIngest($this->connection, ingestFathomPayload([
        'default_summary' => ['markdown_formatted' => "<script>alert(1)</script>\n\n[link](javascript:alert(1))"],
    ]));

    $content = Document::where('project_id', $this->project->id)->sole()->content;

    expect($content)->not->toContain('<script>')
        ->and($content)->not->toContain('javascript:');
});

it('marks the delivery failed when it has neither a transcript nor notes', function () {
    Queue::fake();

    $delivery = runIngest($this->connection, ingestFathomPayload(['transcript' => [], 'default_summary' => null]));

    expect($delivery->status)->toBe(TranscriptDeliveryStatus::Failed)
        ->and($delivery->error)->toBe('The delivery had no transcript or meeting notes.')
        ->and(Document::where('project_id', $this->project->id)->count())->toBe(0);
});

// ── Granola: retries and resends ────────────────────────────────────────────

/**
 * @return array{0: TranscriptDelivery, 1: array<string, string>}
 */
function granolaDelivery($test, array $attributes = []): array
{
    $test->connection->update(['source' => TranscriptSource::Granola]);

    $delivery = TranscriptDelivery::factory()->create(array_merge([
        'transcript_connection_id' => $test->connection->id,
        'external_id' => 'not_AbCdEfGhIjKlMn',
        'title' => null,
    ], $attributes));

    return [$delivery, ['event_type' => 'note.generated', 'note_id' => 'not_AbCdEfGhIjKlMn']];
}

it('imports a fetched granola note and records its title', function () {
    Queue::fake();
    Http::fake(['public-api.granola.ai/*' => Http::response([
        'title' => 'Design review',
        'created_at' => '2026-11-20T15:30:00Z',
        'transcript' => [['speaker' => ['name' => 'Bob'], 'text' => 'Hello.']],
    ])]);
    [$delivery, $payload] = granolaDelivery($this);

    app()->call([new IngestWebhookTranscript($delivery, $payload), 'handle']);

    expect($delivery->fresh()->status)->toBe(TranscriptDeliveryStatus::Imported)
        ->and($delivery->fresh()->title)->toBe('Design review');
    Queue::assertPushed(ImportMeetingTranscript::class, fn (ImportMeetingTranscript $job) => $job->content === 'Bob: Hello.');
});

it('queues another attempt when a granola note is not ready', function () {
    Queue::fake();
    Http::fake(['public-api.granola.ai/*' => Http::response(['code' => 'NOTE_NOT_FOUND'], 404)]);
    [$delivery, $payload] = granolaDelivery($this);

    app()->call([new IngestWebhookTranscript($delivery, $payload), 'handle']);

    expect($delivery->fresh()->status)->toBe(TranscriptDeliveryStatus::Received);
    Queue::assertPushed(IngestWebhookTranscript::class, fn (IngestWebhookTranscript $job) => $job->attempt === 2
        && $job->delay === IngestWebhookTranscript::RETRY_DELAYS[0]);
});

it('gives up on a granola note after the last attempt', function () {
    Queue::fake();
    Http::fake(['public-api.granola.ai/*' => Http::response(['code' => 'NOTE_NOT_FOUND'], 404)]);
    [$delivery, $payload] = granolaDelivery($this);
    $job = new IngestWebhookTranscript($delivery, $payload, count(IngestWebhookTranscript::RETRY_DELAYS) + 1);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(MeetingNotReadyException::class);

    $job->failed(new MeetingNotReadyException('Not available.'));

    expect($delivery->fresh()->status)->toBe(TranscriptDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('Not available.');
    Queue::assertNotPushed(IngestWebhookTranscript::class);
});

it('imports a resent meeting whose first delivery failed', function () {
    Queue::fake();
    [$delivery, $payload] = granolaDelivery($this, ['status' => TranscriptDeliveryStatus::Failed, 'error' => 'Not available.']);

    postSignedFathomWebhook($this, $payload, source: 'granola')->assertAccepted();

    expect($delivery->fresh()->status)->toBe(TranscriptDeliveryStatus::Received)
        ->and($delivery->fresh()->error)->toBeNull();
    Queue::assertPushed(IngestWebhookTranscript::class, 1);
});

it('does not import a resent meeting again once it was imported', function () {
    Queue::fake();
    [, $payload] = granolaDelivery($this, ['status' => TranscriptDeliveryStatus::Imported]);

    postSignedFathomWebhook($this, $payload, source: 'granola')->assertOk()->assertJson(['status' => 'duplicate']);

    Queue::assertNotPushed(IngestWebhookTranscript::class);
});
