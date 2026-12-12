<?php

use App\Contracts\MeetingDriver;
use App\Models\Organization;
use App\Services\MeetingTranscriptService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->org = Organization::create(['name' => 'Test Org']);
    $this->org->forceFill(['meeting_provider' => 'google_meet'])->save();

    $this->driver = Mockery::mock(MeetingDriver::class);
    $this->service = Mockery::mock(MeetingTranscriptService::class)->makePartial();
    $this->service->shouldReceive('driver')->andReturn($this->driver);
    $this->since = now()->subDays(30);
});

function cachedRecording(string $id): array
{
    return ['id' => $id, 'title' => 'Meeting', 'started_at' => '2026-12-01T10:00:00Z', 'duration_minutes' => 30];
}

it('asks the provider once and reuses its list', function () {
    $this->driver->shouldReceive('listRecordings')->once()->andReturn([cachedRecording('rec-1')]);

    expect($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('rec-1')])
        ->and($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('rec-1')]);
});

it('asks the provider again once the cache expires', function () {
    $this->driver->shouldReceive('listRecordings')->twice()->andReturn([cachedRecording('rec-1')], [cachedRecording('rec-2')]);

    $this->service->listRecordings($this->org, $this->since);
    $this->travel(MeetingTranscriptService::RECORDINGS_CACHE_SECONDS + 1)->seconds();

    expect($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('rec-2')]);
});

it('skips the cache when asked for a fresh list', function () {
    $this->driver->shouldReceive('listRecordings')->twice()->andReturn([cachedRecording('rec-1')], [cachedRecording('rec-2')]);

    $this->service->listRecordings($this->org, $this->since);

    expect($this->service->listRecordings($this->org, $this->since, fresh: true))->toBe([cachedRecording('rec-2')])
        ->and($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('rec-2')]);
});

it('keeps each organization and provider separate', function () {
    $otherOrg = Organization::create(['name' => 'Other Org']);
    $otherOrg->forceFill(['meeting_provider' => 'google_meet'])->save();
    $this->driver->shouldReceive('listRecordings')->times(3)->andReturn([cachedRecording('a')], [cachedRecording('b')], [cachedRecording('c')]);

    $this->service->listRecordings($this->org, $this->since);
    expect($this->service->listRecordings($otherOrg, $this->since))->toBe([cachedRecording('b')]);

    $this->org->forceFill(['meeting_provider' => 'zoom'])->save();
    expect($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('c')]);
});

it('does not cache a provider failure', function () {
    $this->driver->shouldReceive('listRecordings')->twice()
        ->andReturnUsing(fn () => throw new RuntimeException('Provider down'), fn () => [cachedRecording('rec-1')]);

    expect(fn () => $this->service->listRecordings($this->org, $this->since))->toThrow(RuntimeException::class)
        ->and($this->service->listRecordings($this->org, $this->since))->toBe([cachedRecording('rec-1')]);
});
