<?php

use App\Models\Organization;
use App\Models\OrgDocument;
use App\Models\User;
use App\Services\MeetingTranscriptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    setPermissionsTeamId(null);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->org = Organization::create(['name' => 'Test Org']);
    $this->org->forceFill(['meeting_provider' => 'google_meet'])->save();

    $this->user = User::factory()->create();
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);

    $this->orgDocument = OrgDocument::create([
        'organization_id' => $this->org->id,
        'creator_id' => $this->user->id,
        'name' => 'Weekly Status',
        'type' => 'status_meeting',
        'content' => 'Notes',
    ]);
});

dataset('org pages', [
    'status meetings' => [fn () => route('status-meetings.index', ['org' => test()->org->id])],
    'org document' => [fn () => route('organizations.documents.show', [test()->org, test()->orgDocument])],
]);

it('does not call the meeting provider when the page loads', function (Closure $url) {
    $service = Mockery::mock(MeetingTranscriptService::class);
    $service->shouldNotReceive('listRecordings');
    app()->instance(MeetingTranscriptService::class, $service);

    $this->actingAs($this->user)
        ->get($url())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('recordingsData'));
})->with('org pages');

it('loads recordings when the recordings tab asks for them', function (Closure $url) {
    $service = Mockery::mock(MeetingTranscriptService::class);
    $service->shouldReceive('listRecordings')->once()->andReturn([
        ['id' => 'rec-1', 'title' => 'Kickoff', 'started_at' => '2026-12-01T10:00:00Z', 'duration_minutes' => 30],
    ]);
    app()->instance(MeetingTranscriptService::class, $service);

    $this->actingAs($this->user)
        ->get($url())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->reloadOnly('recordingsData', fn ($reload) => $reload
                ->has('recordingsData.recordings', 1)
                ->where('recordingsData.recordings.0.id', 'rec-1')
            )
        );
})->with('org pages');
