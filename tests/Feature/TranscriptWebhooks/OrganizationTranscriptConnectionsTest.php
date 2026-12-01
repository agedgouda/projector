<?php

use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptDeliveryStatus;
use App\Enums\TranscriptSource;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TranscriptConnection;
use App\Models\TranscriptDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

    $this->apiKey = Str::random(32);
    $this->vendorSecret = 'whsec_'.base64_encode(random_bytes(24));
});

function connectFathom($test, array $overrides = [])
{
    return $test->actingAs($test->user)->post(route('organizations.transcript-connections.store', $test->org), array_merge([
        'source' => 'fathom',
        'project_id' => $test->project->id,
        'api_key' => $test->apiKey,
        'content_preference' => 'transcript',
    ], $overrides));
}

// ── Store ───────────────────────────────────────────────────────────────────

it('registers a fathom webhook with the api key and stores the connection', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks' => Http::response(['id' => 4242, 'secret' => $this->vendorSecret], 201),
    ]);

    connectFathom($this)->assertRedirect(route('organizations.index', ['org' => $this->org->id, 'tab' => 'configuration']));

    $connection = TranscriptConnection::sole();

    expect($connection->source)->toBe(TranscriptSource::Fathom)
        ->and($connection->project_id)->toBe($this->project->id)
        ->and($connection->organization_id)->toBe($this->org->id)
        ->and($connection->signing_secret)->toBe($this->vendorSecret)
        ->and($connection->api_key)->toBe($this->apiKey)
        ->and($connection->vendor_webhook_id)->toBe('4242')
        ->and($connection->content_preference)->toBe(TranscriptContentPreference::Transcript)
        ->and($connection->created_by_user_id)->toBe($this->user->id);

    Http::assertSent(function (HttpRequest $request) use ($connection) {
        $token = Str::afterLast($request['destination_url'], '/');

        return $request->method() === 'POST'
            && $request['destination_url'] === route('api.v1.ingest.transcripts', ['source' => 'fathom', 'token' => $token])
            && $request->hasHeader('X-Api-Key', $this->apiKey)
            && $request['include_transcript'] === true
            && $request['include_summary'] === true
            && TranscriptConnection::hashToken($token) === $connection->token_hash;
    });
});

it('stores the secret and api key encrypted', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks' => Http::response(['id' => 1, 'secret' => $this->vendorSecret], 201),
    ]);

    connectFathom($this);

    $raw = TranscriptConnection::query()->toBase()->sole();

    expect($raw->signing_secret)->not->toBe($this->vendorSecret)
        ->and($raw->api_key)->not->toBe($this->apiKey);
});

it('shows a key error and saves nothing when fathom rejects the api key', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks' => Http::response(['error' => 'unauthorized'], 401),
    ]);

    connectFathom($this)->assertSessionHasErrors(['api_key' => "Fathom didn't accept that API key."]);

    expect(TranscriptConnection::count())->toBe(0);
});

it('shows a retry error when fathom is down', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks' => Http::response('oops', 503),
    ]);

    connectFathom($this)->assertSessionHasErrors(['api_key' => "Fathom couldn't be reached. Try again in a moment."]);

    expect(TranscriptConnection::count())->toBe(0);
});

it('explains other registration failures', function (int $status, string $message) {
    Http::fake(['public-api.granola.ai/v1/webhook-endpoints' => Http::response([], $status)]);

    connectFathom($this, ['source' => 'granola'])->assertSessionHasErrors(['api_key' => $message]);

    expect(TranscriptConnection::count())->toBe(0);
})->with([
    [404, "Granola webhooks aren't available for that account."],
    [400, 'Granola refused to register the webhook.'],
    [429, "Granola couldn't be reached. Try again in a moment."],
]);

it('registers a granola webhook and stores the connection', function () {
    Http::fake([
        'public-api.granola.ai/v1/webhook-endpoints' => Http::response(['id' => 'whe_AbCdEfGhIjKlMn', 'signing_secret' => $this->vendorSecret], 201),
    ]);

    connectFathom($this, ['source' => 'granola'])->assertSessionHasNoErrors();

    $connection = TranscriptConnection::sole();

    expect($connection->source)->toBe(TranscriptSource::Granola)
        ->and($connection->signing_secret)->toBe($this->vendorSecret)
        ->and($connection->vendor_webhook_id)->toBe('whe_AbCdEfGhIjKlMn');
});

it('connects fireflies by showing the url and secret once', function () {
    Http::fake(['api.fireflies.ai/graphql' => Http::response(['data' => ['user' => ['user_id' => 'u1']]])]);

    connectFathom($this, ['source' => 'fireflies', 'content_preference' => 'both'])->assertSessionHasNoErrors();

    $connection = TranscriptConnection::sole();

    expect($connection->source)->toBe(TranscriptSource::Fireflies)
        ->and($connection->content_preference)->toBe(TranscriptContentPreference::Both)
        ->and($connection->vendor_webhook_id)->toBeNull();

    expect(session('transcriptSetup'))->toBeString()->not->toContain($connection->signing_secret);

    $setup = null;

    $this->get(route('organizations.index', ['org' => $this->org->id]))
        ->assertInertia(function ($page) use (&$setup) {
            $setup = $page->toArray()['props']['transcriptSetup'];
        });

    expect($setup['source_label'])->toBe('Fireflies')
        ->and($setup['secret'])->toBe($connection->signing_secret);

    $url = $setup['url'];
    $token = Str::afterLast($url, '/');

    expect($url)->toBe(route('api.v1.ingest.transcripts', ['source' => 'fireflies', 'token' => $token]))
        ->and(TranscriptConnection::hashToken($token))->toBe($connection->token_hash);

    $this->get(route('organizations.index', ['org' => $this->org->id]))
        ->assertInertia(fn ($page) => $page->where('transcriptSetup', null));
});

it('does not show the setup on another organization', function () {
    Http::fake(['api.fireflies.ai/graphql' => Http::response(['data' => ['user' => ['user_id' => 'u1']]])]);

    $otherOrg = Organization::create(['name' => 'Other Org']);
    $otherOrg->users()->attach($this->user->id, ['role' => 'org-admin']);

    connectFathom($this, ['source' => 'fireflies'])->assertSessionHasNoErrors();

    $this->get(route('organizations.index', ['org' => $otherOrg->id]))
        ->assertInertia(fn ($page) => $page->where('transcriptSetup', null));
});

it('saves nothing when fireflies rejects the api key', function () {
    Http::fake(['api.fireflies.ai/graphql' => Http::response(['errors' => [['code' => 'auth_failed', 'message' => 'Invalid API key']]])]);

    connectFathom($this, ['source' => 'fireflies'])->assertSessionHasErrors(['api_key' => "Fireflies didn't accept that API key."]);

    expect(TranscriptConnection::count())->toBe(0);
});

it('requires a source, project, api key and content preference', function () {
    Http::fake();

    $this->actingAs($this->user)
        ->post(route('organizations.transcript-connections.store', $this->org), [])
        ->assertSessionHasErrors(['source', 'project_id', 'api_key', 'content_preference']);

    Http::assertNothingSent();
});

it('rejects an unsupported source', function () {
    Http::fake();

    connectFathom($this, ['source' => 'not-a-notetaker'])->assertSessionHasErrors(['source']);

    Http::assertNothingSent();
});

it('hides connecting a notetaker from non-admins', function () {
    Http::fake();

    $member = User::factory()->create();
    $this->org->users()->attach($member->id, ['role' => 'team-member']);

    $this->actingAs($member)
        ->post(route('organizations.transcript-connections.store', $this->org), [])
        ->assertNotFound();

    Http::assertNothingSent();
});

it('rejects connecting a project from another organization', function () {
    Http::fake();

    $otherOrg = Organization::create(['name' => 'Other Org']);
    $otherClient = Client::create([
        'organization_id' => $otherOrg->id,
        'company_name' => 'Other Client',
        'contact_name' => 'John Doe',
        'contact_phone' => '555-5678',
    ]);
    $otherProject = Project::create(['name' => 'Other Project', 'client_id' => $otherClient->id]);

    connectFathom($this, ['project_id' => $otherProject->id])->assertNotFound();

    Http::assertNothingSent();
    expect(TranscriptConnection::count())->toBe(0);
});

// ── Destroy ─────────────────────────────────────────────────────────────────

it('unregisters the fathom webhook and deletes the connection', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks/*' => Http::response(null, 204),
    ]);

    $connection = TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
        'api_key' => $this->apiKey,
        'vendor_webhook_id' => '4242',
    ]);

    $this->actingAs($this->user)
        ->delete(route('organizations.transcript-connections.destroy', [$this->org, $connection]))
        ->assertRedirect(route('organizations.index', ['org' => $this->org->id, 'tab' => 'configuration']));

    expect(TranscriptConnection::count())->toBe(0);

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/webhooks/4242')
        && $request->hasHeader('X-Api-Key', $this->apiKey));
});

it('still deletes the connection when fathom fails to unregister', function () {
    Http::fake([
        'api.fathom.ai/external/v1/webhooks/*' => Http::response('gone', 500),
    ]);

    $connection = TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
    ]);

    $this->actingAs($this->user)
        ->delete(route('organizations.transcript-connections.destroy', [$this->org, $connection]))
        ->assertRedirect();

    expect(TranscriptConnection::count())->toBe(0);
});

it('refuses to delete another organization\'s connection', function () {
    Http::fake();

    $otherOrg = Organization::create(['name' => 'Other Org']);
    $otherClient = Client::create([
        'organization_id' => $otherOrg->id,
        'company_name' => 'Other Client',
        'contact_name' => 'John Doe',
        'contact_phone' => '555-5678',
    ]);
    $otherProject = Project::create(['name' => 'Other Project', 'client_id' => $otherClient->id]);

    $connection = TranscriptConnection::factory()->create([
        'organization_id' => $otherOrg->id,
        'project_id' => $otherProject->id,
    ]);

    $this->actingAs($this->user)
        ->delete(route('organizations.transcript-connections.destroy', [$this->org, $connection]))
        ->assertNotFound();

    expect(TranscriptConnection::count())->toBe(1);
    Http::assertNothingSent();
});

// ── Organization dashboard ──────────────────────────────────────────────────

it('lists connections with their recent deliveries on the configuration tab', function () {
    $connection = TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
    ]);
    TranscriptDelivery::factory()->create([
        'transcript_connection_id' => $connection->id,
        'title' => 'Kickoff call',
        'status' => TranscriptDeliveryStatus::Failed,
        'error' => 'The delivery had no transcript or meeting notes.',
    ]);

    $this->actingAs($this->user)
        ->get(route('organizations.index', ['org' => $this->org->id]))
        ->assertInertia(fn ($page) => $page
            ->has('transcriptConnections', 1)
            ->where('transcriptConnections.0.source_label', 'Fathom')
            ->where('transcriptConnections.0.project.name', 'Test Project')
            ->has('transcriptConnections.0.deliveries', 1)
            ->where('transcriptConnections.0.deliveries.0.title', 'Kickoff call')
            ->where('transcriptConnections.0.deliveries.0.status', 'failed')
            ->where('transcriptSources.0.value', 'fathom')
            ->has('transcriptProjects', 1)
            ->missing('transcriptConnections.0.signing_secret')
            ->missing('transcriptConnections.0.api_key')
        );
});

it('shows no connections to non-admins', function () {
    TranscriptConnection::factory()->create([
        'organization_id' => $this->org->id,
        'project_id' => $this->project->id,
    ]);

    $member = User::factory()->create();
    $this->org->users()->attach($member->id, ['role' => 'team-member']);

    $this->actingAs($member)
        ->get(route('organizations.index', ['org' => $this->org->id]))
        ->assertInertia(fn ($page) => $page
            ->has('transcriptConnections', 0)
            ->has('transcriptProjects', 0)
        );
});
