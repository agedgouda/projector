<?php

use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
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
    $this->project = Project::create(['name' => 'Test Project', 'client_id' => $this->client->id]);

    $this->user = User::factory()->create();
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);
});

it('sends the organization list, favorites, usage and pending imports on a full visit', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('organizations', 1)
            ->has('favoriteProjects')
            ->where('orgMembership.usage.projects', 1)
            ->where('pendingImportsCount', 0)
        );
});

it('skips the organization list, favorites, usage and pending imports on a partial reload', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertOk()
        ->assertInertia(function ($page) {
            DB::enableQueryLog();

            $page->reloadOnly('calendarItems', fn ($reload) => $reload
                ->missing('organizations')
                ->missing('favoriteProjects')
                ->missing('orgMembership')
                ->missing('pendingImportsCount')
            );

            $sharedPropQueries = collect(DB::getQueryLog())->filter(fn (array $entry) => preg_match(
                '/ai_usage_logs|favorite_project|pending_imports/',
                $entry['query'],
            ));

            expect($sharedPropQueries)->toBeEmpty();
        });
});

it('reuses the usage counts between requests', function () {
    $this->actingAs($this->user)->get(route('projects.show', $this->project))->assertOk();

    DB::enableQueryLog();
    $this->get(route('projects.show', $this->project))->assertOk();

    $usageQueries = collect(DB::getQueryLog())->filter(fn (array $entry) => str_contains($entry['query'], 'ai_usage_logs'));

    expect($usageQueries)->toBeEmpty();
});

it('updates the usage counts as soon as a project or client is added', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page
            ->where('orgMembership.usage.projects', 1)
            ->where('orgMembership.usage.clients', 1)
        );

    Project::create(['name' => 'Second Project', 'client_id' => $this->client->id]);
    Client::create([
        'organization_id' => $this->org->id,
        'company_name' => 'Second Client',
        'contact_name' => 'John Doe',
        'contact_phone' => '555-9876',
    ]);

    $this->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page
            ->where('orgMembership.usage.projects', 2)
            ->where('orgMembership.usage.clients', 2)
        );
});

it('shows a changed organization setting right away', function () {
    $this->actingAs($this->user)
        ->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->where('orgMembership.uses_task_start_dates', false));

    $this->org->forceFill(['uses_task_start_dates' => true])->save();

    $this->get(route('projects.show', $this->project))
        ->assertInertia(fn ($page) => $page->where('orgMembership.uses_task_start_dates', true));
});

it('caps queue workers for the one-cpu production server', function () {
    expect(config('horizon.environments.production.supervisor-1.maxProcesses'))->toBe((int) env('HORIZON_MAX_PROCESSES', 2))
        ->and(config('horizon.environments.production.supervisor-recordings.maxProcesses'))->toBe((int) env('HORIZON_RECORDINGS_MAX_PROCESSES', 1));
});
