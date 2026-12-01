<?php

namespace App\Contracts;

use App\Enums\TranscriptContentPreference;
use App\Models\TranscriptConnection;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Http\Request;

/**
 * One meeting notetaker's side of webhook ingestion — the webhook counterpart to MeetingDriver.
 * TranscriptWebhookController calls verify() and parse() inline (the vendor is waiting on the
 * response); IngestWebhookTranscript calls resolve() later on the queue, since that may need an
 * API call back to the vendor.
 */
interface TranscriptWebhookAdapter
{
    /**
     * Whether the request carries a valid signature for this connection's signing secret.
     * Must read the raw body, never re-serialized JSON.
     */
    public function verify(Request $request, TranscriptConnection $connection): bool;

    /**
     * The meeting this delivery is about, or null for an event this connection doesn't act on.
     */
    public function parse(Request $request, TranscriptConnection $connection): ?WebhookEvent;

    /**
     * Turn a parsed event into the content to import, honoring the connection's preference when
     * the vendor sent both kinds, or null when the delivery carried nothing importable.
     *
     * @throws MeetingNotReadyException when the vendor may be able to provide it later
     */
    public function resolve(TranscriptConnection $connection, WebhookEvent $event, TranscriptContentPreference $preference): ?IncomingMeeting;

    /**
     * Register Projector's ingest URL with the vendor using the user's API key. A vendor with no
     * API for that (see TranscriptSource::registersWebhook()) gets its key checked and a secret
     * generated instead, with no id.
     *
     * @return array{id: string|null, secret: string}
     */
    public function register(string $apiKey, string $destinationUrl): array;

    /**
     * Remove a webhook register() created. Best-effort — the caller deletes the connection either way.
     */
    public function unregister(TranscriptConnection $connection): void;
}
