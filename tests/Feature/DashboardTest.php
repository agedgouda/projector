<?php

use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirectContains(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $org = Organization::factory()->create();
    $org->users()->attach($user->id, ['role' => 'org-admin']);
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertStatus(200);
});

test('guests are redirected from the all tasks board to the login page', function () {
    $this->get(route('dashboard.all'))->assertRedirectContains(route('login'));
});

test('authenticated users without an organization are redirected to setup', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('organization.setup'));
});

describe('last project redirect', function () {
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
    });

    it('redirects to the last viewed project', function () {
        $this->actingAs($this->user)
            ->withCookie('last_project_id', $this->project->id)
            ->get(route('dashboard'))
            ->assertRedirect(route('projects.show', $this->project));
    });

    it('shows the dashboard when no project was viewed yet', function () {
        $this->actingAs($this->user)
            ->get(route('dashboard'))
            ->assertOk();
    });

    it('shows the dashboard when the last project is inactive', function () {
        $this->project->update(['inactive' => true]);

        $this->actingAs($this->user)
            ->withCookie('last_project_id', $this->project->id)
            ->get(route('dashboard'))
            ->assertOk();
    });

    it('shows the dashboard when the last project no longer exists', function () {
        $this->actingAs($this->user)
            ->withCookie('last_project_id', (string) Str::uuid())
            ->get(route('dashboard'))
            ->assertOk();
    });

    it('shows the dashboard when the last project belongs to another organization', function () {
        $otherOrg = Organization::create(['name' => 'Other Org']);
        $otherClient = Client::create([
            'organization_id' => $otherOrg->id,
            'company_name' => 'Other Client',
            'contact_name' => 'John Doe',
            'contact_phone' => '555-9876',
        ]);
        $otherProject = Project::create([
            'name' => 'Other Project',
            'client_id' => $otherClient->id,
        ]);

        $this->actingAs($this->user)
            ->withCookie('last_project_id', $otherProject->id)
            ->get(route('dashboard'))
            ->assertOk();
    });

    it('always shows the all tasks board, even with a last viewed project', function () {
        $this->actingAs($this->user)
            ->withCookie('last_project_id', $this->project->id)
            ->get(route('dashboard.all'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Dashboard/Index'));
    });

    it('shows the dashboard after switching to a different organization', function () {
        $otherOrg = Organization::create(['name' => 'Other Org']);
        $otherOrg->users()->attach($this->user->id, ['role' => 'org-admin']);

        $this->actingAs($this->user)
            ->withCookie('last_project_id', $this->project->id)
            ->get(route('dashboard', ['org' => $otherOrg->id]))
            ->assertOk();
    });
});
