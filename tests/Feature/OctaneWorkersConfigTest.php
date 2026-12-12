<?php

it('reads the octane worker count from OCTANE_WORKERS, defaulting to one per cpu', function () {
    expect(config()->has('octane.workers'))->toBeTrue()
        ->and(config('octane.workers'))->toBe(env('OCTANE_WORKERS', 'auto'));
});
