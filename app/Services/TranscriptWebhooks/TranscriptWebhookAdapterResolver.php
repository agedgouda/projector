<?php

namespace App\Services\TranscriptWebhooks;

use App\Contracts\TranscriptWebhookAdapter;
use App\Enums\TranscriptSource;
use App\Services\TranscriptWebhooks\Adapters\FathomAdapter;
use App\Services\TranscriptWebhooks\Adapters\FirefliesAdapter;
use App\Services\TranscriptWebhooks\Adapters\GranolaAdapter;

/**
 * Maps each TranscriptSource to its adapter — the webhook counterpart to
 * MeetingTranscriptService::driver(). Resolved through the container so adapters can be
 * swapped out in tests.
 */
class TranscriptWebhookAdapterResolver
{
    public function for(TranscriptSource $source): TranscriptWebhookAdapter
    {
        return match ($source) {
            TranscriptSource::Fathom => app(FathomAdapter::class),
            TranscriptSource::Granola => app(GranolaAdapter::class),
            TranscriptSource::Fireflies => app(FirefliesAdapter::class),
        };
    }
}
