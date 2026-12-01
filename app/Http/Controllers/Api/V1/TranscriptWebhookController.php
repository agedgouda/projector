<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TranscriptDeliveryStatus;
use App\Enums\TranscriptSource;
use App\Http\Controllers\Controller;
use App\Jobs\IngestWebhookTranscript;
use App\Models\TranscriptConnection;
use App\Models\TranscriptDelivery;
use App\Services\TranscriptWebhooks\TranscriptWebhookAdapterResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The one public endpoint every meeting notetaker's webhook posts to. The vendor is waiting on
 * this response (Fathom, Granola and Fireflies all retry or give up within 15–30 seconds), so
 * everything here stays local: look up the connection, verify the signature, dedupe, queue.
 * Anything that may call back to the vendor happens in IngestWebhookTranscript.
 */
class TranscriptWebhookController extends Controller
{
    public function __invoke(Request $request, TranscriptSource $source, string $token, TranscriptWebhookAdapterResolver $adapters): JsonResponse
    {
        $connection = TranscriptConnection::query()
            ->where('token_hash', TranscriptConnection::hashToken($token))
            ->first();

        if ($connection === null || $connection->source !== $source) {
            abort(404);
        }

        $adapter = $adapters->for($source);

        if (! $adapter->verify($request, $connection)) {
            abort(401, 'Invalid webhook signature.');
        }

        $connection->forceFill(['last_received_at' => now()])->save();

        $event = $adapter->parse($request, $connection);

        if ($event === null) {
            return response()->json(['status' => 'ignored']);
        }

        // createOrFirst rather than create + catch: it wraps the insert in a savepoint, so a
        // duplicate's unique violation never aborts an enclosing Postgres transaction.
        $delivery = TranscriptDelivery::createOrFirst(
            ['transcript_connection_id' => $connection->id, 'external_id' => $event->externalId],
            [
                'title' => $event->title !== null ? mb_substr($event->title, 0, 255) : null,
                'status' => TranscriptDeliveryStatus::Received,
            ],
        );

        if (! $delivery->wasRecentlyCreated && ! $this->reopenFailed($delivery)) {
            return response()->json(['status' => 'duplicate']);
        }

        IngestWebhookTranscript::dispatch($delivery, $event->payload);

        return response()->json(['status' => 'accepted'], 202);
    }

    /**
     * A failed delivery that never produced a document gets another chance when the vendor sends
     * the meeting again — Granola can announce a shared note before its summary is readable. The
     * conditional update makes sure only one of two simultaneous resends wins.
     */
    private function reopenFailed(TranscriptDelivery $delivery): bool
    {
        return TranscriptDelivery::query()
            ->whereKey($delivery->id)
            ->where('status', TranscriptDeliveryStatus::Failed)
            ->whereNull('document_id')
            ->update(['status' => TranscriptDeliveryStatus::Received, 'error' => null]) === 1;
    }
}
