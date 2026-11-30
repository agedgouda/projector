<?php

namespace App\Services\TranscriptWebhooks;

/**
 * A verified webhook delivery, reduced to what ingestion needs: the vendor's stable meeting id
 * (the dedupe key) plus the decoded payload for the adapter's resolve() step.
 */
final readonly class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $externalId,
        public ?string $title,
        public array $payload,
    ) {}
}
