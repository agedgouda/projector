<?php

use App\Models\Client;
use App\Models\Comment;
use App\Models\Document;
use App\Models\DocumentTypeDefinition;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\MeetingTranscriptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    setPermissionsTeamId(null);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->org = Organization::create(['name' => 'Test Org']);
    $this->client = Client::create([
        'organization_id' => $this->org->id,
        'company_name' => 'Test Client',
        'contact_name' => 'Jane Doe',
        'contact_phone' => '555-1234',
    ]);
    $this->project = Project::create([
        'name' => 'Test Project',
        'client_id' => $this->client->id,
    ]);
    $this->otherProject = Project::create([
        'name' => 'Other Project',
        'client_id' => $this->client->id,
    ]);

    $this->user = User::factory()->create();
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);

    $this->document = Document::create([
        'project_id' => $this->project->id,
        'name' => 'Own Document',
        'type' => 'intake',
        'content' => 'Test content',
        'processed_at' => now(),
    ]);
    Document::create([
        'project_id' => $this->otherProject->id,
        'name' => 'Other Document',
        'type' => 'intake',
        'content' => 'Test content',
        'processed_at' => now(),
    ]);

    Comment::create([
        'body' => 'A comment',
        'user_id' => $this->user->id,
        'commentable_id' => $this->document->id,
        'commentable_type' => Document::class,
    ]);
});

it('lists projects for the switcher without their documents', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Projects/Show')
            ->has('projects', 2)
            ->missing('projects.0.documents')
            ->missing('projects.1.documents')
            ->has('projects.0.kanban_columns')
            ->has('projects.0.categories')
            ->has('projects.0.client.organization.users')
        );
});

it('sends the current project documents without their comments', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('currentProject.documents', 1)
            ->where('currentProject.documents.0.name', 'Own Document')
            ->missing('currentProject.documents.0.comments')
            ->missing('currentProject.children')
        );
});

it('defers the calendar items', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('calendarItems')
            ->loadDeferredProps(fn ($reload) => $reload->has('calendarItems'))
        );
});

it('still returns a document comments from the comments endpoint', function () {
    $this->actingAs($this->user)
        ->getJson(route('comments.index', ['type' => 'document', 'id' => $this->document->id]))
        ->assertOk()
        ->assertJsonCount(1, 'comments')
        ->assertJsonPath('comments.0.body', 'A comment');
});

it('keeps task text on the board but leaves document text off the page', function () {
    DocumentTypeDefinition::create([
        'organization_id' => null,
        'key' => 'action_items',
        'label' => 'Action Items',
        'is_task' => true,
        'order' => 1,
    ]);
    Document::create([
        'project_id' => $this->project->id,
        'parent_id' => $this->document->id,
        'name' => 'A Task',
        'type' => 'action_items',
        'content' => 'Task text',
        'processed_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('currentProject.documents', 2)
            ->missing('currentProject.documents.0.content')
            ->missing('currentProject.documents.1.content')
            ->missing('currentProject.documents.0.embedding')
            ->has("kanbanData.{$this->project->id}", 1)
            ->where("kanbanData.{$this->project->id}.0.content", 'Task text')
        );
});

it('still sends event text to the calendar', function () {
    Document::create([
        'project_id' => $this->project->id,
        'name' => 'Launch Party',
        'type' => 'event',
        'content' => 'Event details',
        'external_due_at' => '2026-09-10',
    ]);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->loadDeferredProps(fn ($reload) => $reload
                ->has('calendarItems', 1)
                ->where('calendarItems.0.content', 'Event details')
            )
        );
});

it('does not call the meeting provider when a project page loads', function () {
    $this->org->forceFill(['meeting_provider' => 'google_meet'])->save();
    $service = Mockery::mock(MeetingTranscriptService::class);
    $service->shouldNotReceive('listRecordings');
    app()->instance(MeetingTranscriptService::class, $service);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('recordingsData')
            ->loadDeferredProps(fn ($reload) => $reload->missing('recordingsData'))
        );
});

it('loads recordings only when the recordings tab asks for them', function () {
    $this->org->forceFill(['meeting_provider' => 'google_meet'])->save();
    $service = Mockery::mock(MeetingTranscriptService::class);
    $service->shouldReceive('listRecordings')->once()->andReturn([
        ['id' => 'rec-1', 'title' => 'Kickoff', 'started_at' => '2026-12-01T10:00:00Z', 'duration_minutes' => 30],
    ]);
    app()->instance(MeetingTranscriptService::class, $service);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('recordingsData')
            ->reloadOnly('recordingsData', fn ($reload) => $reload
                ->has('recordingsData.recordings', 1)
                ->where('recordingsData.recordings.0.id', 'rec-1')
                ->where('recordingsData.providerError', null)
            )
        );
});

it('asks for a fresh recordings list only when the refresh header is sent', function () {
    $this->org->forceFill(['meeting_provider' => 'google_meet'])->save();
    $service = Mockery::mock(MeetingTranscriptService::class);
    $service->shouldReceive('listRecordings')->once()->withArgs(fn ($org, $since, $fresh = false) => $fresh === false)->andReturn([]);
    $service->shouldReceive('listRecordings')->once()->withArgs(fn ($org, $since, $fresh = false) => $fresh === true)->andReturn([]);
    app()->instance(MeetingTranscriptService::class, $service);

    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->reloadOnly('recordingsData', fn ($reload) => $reload->has('recordingsData')));

    $version = $this->get(route('projects.show', $this->project))->viewData('page')['version'];
    $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'Projects/Show',
        'X-Inertia-Partial-Data' => 'recordingsData',
        'X-Refresh-Recordings' => '1',
    ])->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertJsonPath('props.recordingsData.recordings', []);
});

it('looks up the documents table columns only once per worker', function () {
    $this->actingAs($this->user)->get(route('projects.show', $this->project))->assertOk();

    DB::enableQueryLog();
    $this->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('currentProject.documents.0.name', 'Own Document')
            ->loadDeferredProps(fn ($reload) => $reload->has('calendarItems'))
        );

    $columnLookups = collect(DB::getQueryLog())
        ->filter(fn (array $entry) => str_contains($entry['query'], 'a.attname as name'));

    expect($columnLookups)->toBeEmpty();
});
