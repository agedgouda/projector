<?php

use App\Models\Client;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    setPermissionsTeamId(null);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->org = Organization::create(['name' => 'Test Org']);
    $client = Client::create([
        'organization_id' => $this->org->id,
        'company_name' => 'Test Client',
        'contact_name' => 'Jane Doe',
        'contact_phone' => '555-1234',
    ]);
    $this->project = Project::create(['name' => 'Test Project', 'client_id' => $client->id]);

    $this->member = User::factory()->create();
    $this->org->users()->attach($this->member->id, ['role' => 'team-member']);

    $this->outsider = User::factory()->create();
    Organization::create(['name' => 'Other Org'])->users()->attach($this->outsider->id, ['role' => 'org-admin']);

    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole('super-admin');
});

function channelAllows(string $channel, User $user, string $id): bool
{
    return (bool) Broadcast::driver()->getChannels()[$channel]($user, $id);
}

it('lets organization members and super-admins listen to an organization', function () {
    expect(channelAllows('organization.{id}', $this->member, $this->org->id))->toBeTrue()
        ->and(channelAllows('organization.{id}', $this->superAdmin, $this->org->id))->toBeTrue()
        ->and(channelAllows('organization.{id}', $this->outsider, $this->org->id))->toBeFalse();
});

it('lets super-admins listen while another organization is the team context', function () {
    setPermissionsTeamId($this->org->id);

    expect(channelAllows('organization.{id}', $this->superAdmin, $this->org->id))->toBeTrue();
});

it('lets only people who can view a project listen to it', function () {
    expect(channelAllows('project.{id}', $this->member, $this->project->id))->toBeTrue()
        ->and(channelAllows('project.{id}', $this->superAdmin, $this->project->id))->toBeTrue()
        ->and(channelAllows('project.{id}', $this->outsider, $this->project->id))->toBeFalse();
});

it('refuses a project that does not exist', function () {
    expect(channelAllows('project.{id}', $this->superAdmin, (string) Str::uuid()))->toBeFalse();
});

it('lets users listen only to their own channel', function () {
    expect(channelAllows('user.{id}', $this->member, (string) $this->member->id))->toBeTrue()
        ->and(channelAllows('user.{id}', $this->member, (string) $this->outsider->id))->toBeFalse();
});
