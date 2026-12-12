<?php

use App\Models\Client;
use App\Models\Comment;
use App\Models\Document;
use App\Models\DocumentTypeDefinition;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    $this->user = User::factory()->create();
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);

    DocumentTypeDefinition::create([
        'organization_id' => null,
        'key' => 'action_items',
        'label' => 'Action Items',
        'is_task' => true,
        'order' => 1,
    ]);

    $this->intake = Document::create([
        'project_id' => $this->project->id,
        'name' => 'Intake Transcript',
        'type' => 'intake',
        'content' => 'A long transcript',
        'processed_at' => now(),
    ]);
    $this->task = Document::create([
        'project_id' => $this->project->id,
        'parent_id' => $this->intake->id,
        'name' => 'A Task',
        'type' => 'action_items',
        'content' => 'Do it',
        'processed_at' => now(),
    ]);

    Comment::create([
        'body' => 'A comment',
        'user_id' => $this->user->id,
        'commentable_id' => $this->task->id,
        'commentable_type' => Document::class,
    ]);
});

it('shows only task documents on the board, without comments', function () {
    $this->actingAs($this->user)
        ->get(route('dashboard.all'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard/Index')
            ->has("kanbanData.{$this->project->id}", 1)
            ->where("kanbanData.{$this->project->id}.0.name", 'A Task')
            ->missing("kanbanData.{$this->project->id}.0.comments")
        );
});

it('lists the board projects without their documents', function () {
    $this->actingAs($this->user)
        ->get(route('dashboard.all'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('projects', 1)
            ->missing('projects.0.documents')
            ->has('projects.0.kanban_columns')
        );
});

it('sends the ids of documents that have AI-generated children', function () {
    $this->actingAs($this->user)
        ->get(route('dashboard.all'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('aiProcessedParentIds', [$this->intake->id])
        );
});
