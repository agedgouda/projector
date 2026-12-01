<?php

namespace App\Jobs;

use App\Enums\MeetingContentKind;
use App\Enums\TranscriptDeliveryStatus;
use App\Models\Document;
use App\Models\TranscriptDelivery;
use App\Services\IntakeImportService;
use App\Services\TranscriptWebhooks\IncomingMeeting;
use App\Services\TranscriptWebhooks\MeetingNotReadyException;
use App\Services\TranscriptWebhooks\TranscriptWebhookAdapterResolver;
use App\Services\TranscriptWebhooks\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Throwable;

/**
 * Imports one verified webhook delivery (queued by TranscriptWebhookController). A transcript
 * goes through IntakeImportService::createIntake() — the exact pipeline the Transcripts tab
 * uses, so ImportMeetingTranscript, ProcessDocumentAI and DocumentImportFinalizer all run
 * unchanged. The vendor's own notes are already finished content, so they're saved straight
 * as a Meeting Notes document with no AI step, the same as importing a file "as" that type. When
 * both are wanted, the transcript is kept as an intake with those notes as its Meeting Notes.
 */
class IngestWebhookTranscript implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Not retried by the queue: a failure after the document was created would import the
     * meeting twice. Only a fetch that isn't ready yet is tried again (see RETRY_DELAYS).
     * The failure is recorded on the delivery instead, where the Configuration tab shows it.
     */
    public int $tries = 1;

    /**
     * Under the queue's 90-second retry_after, so a slow fetch is never handed to a second worker.
     */
    public int $timeout = 80;

    /**
     * Seconds before each further attempt at a meeting the vendor couldn't provide yet.
     */
    public const RETRY_DELAYS = [60, 300, 900];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public TranscriptDelivery $delivery,
        public array $payload,
        public int $attempt = 1,
    ) {}

    public function handle(TranscriptWebhookAdapterResolver $adapters, IntakeImportService $intake): void
    {
        $connection = $this->delivery->connection;
        $project = $connection->project;

        $event = new WebhookEvent($this->delivery->external_id, $this->delivery->title, $this->payload);

        try {
            $meeting = $adapters->for($connection->source)->resolve($connection, $event, $connection->content_preference);
        } catch (MeetingNotReadyException $e) {
            $delay = self::RETRY_DELAYS[$this->attempt - 1] ?? null;

            if ($delay === null) {
                throw $e;
            }

            self::dispatch($this->delivery, $this->payload, $this->attempt + 1)->delay($delay);

            return;
        }

        if ($meeting === null) {
            $this->delivery->update([
                'status' => TranscriptDeliveryStatus::Failed,
                'error' => 'The delivery had no transcript or meeting notes.',
            ]);

            return;
        }

        $metadata = array_filter([
            'import_source' => $connection->source->value,
            'external_id' => $this->delivery->external_id,
            'meeting_started_at' => $meeting->startedAt,
        ]);

        $documentId = match (true) {
            $meeting->kind === MeetingContentKind::Notes => $this->createNotesDocument($meeting->title, $meeting->content, $metadata),
            $meeting->notes !== null => $this->createTranscriptWithNotes($meeting, $meeting->notes, $metadata),
            default => $intake->createIntake($project, $meeting->title, null, $meeting->content, null, null, $metadata, $connection->created_by_user_id)->target->id,
        };

        $this->delivery->update([
            'title' => $this->delivery->title ?? mb_substr($meeting->title, 0, 255),
            'status' => TranscriptDeliveryStatus::Imported,
            'content_kind' => $meeting->kind,
            'document_id' => $documentId,
            'error' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function createTranscriptWithNotes(IncomingMeeting $meeting, string $notes, array $metadata): string
    {
        // processed_at is set so the observer doesn't generate notes of its own for this intake.
        $transcript = $this->createDocument([
            'type' => config('workflow.intake_key'),
            'name' => $meeting->title,
            'content' => $meeting->content,
            'processed_at' => now(),
            'metadata' => $metadata,
        ]);

        // Recorded before the notes exist, so a failure there can't reopen this delivery and
        // import the transcript twice.
        $this->delivery->update(['document_id' => $transcript->id]);

        return $this->createNotesDocument($meeting->title, $notes, $metadata, $transcript->id);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function createNotesDocument(string $title, string $markdown, array $metadata, ?string $parentId = null): string
    {
        return $this->createDocument([
            'parent_id' => $parentId,
            'type' => config('workflow.action_items_key'),
            'name' => $title,
            // Escaped, unlike ProcessDocumentAI's own conversion: this Markdown comes from an
            // outside vendor, so any raw HTML or javascript: links in it must not render.
            'content' => (new GithubFlavoredMarkdownConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]))
                ->convert($markdown)
                ->getContent(),
            'processed_at' => now(),
            'metadata' => $metadata,
        ])->id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createDocument(array $attributes): Document
    {
        $connection = $this->delivery->connection;

        if ($connection->created_by_user_id !== null) {
            $attributes['creator_id'] = $connection->created_by_user_id;
        }

        return $connection->project->documents()->create($attributes);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('IngestWebhookTranscript failed', [
            'transcript_delivery_id' => $this->delivery->id,
            'message' => $exception->getMessage(),
        ]);

        $this->delivery->update([
            'status' => TranscriptDeliveryStatus::Failed,
            'error' => mb_substr($exception->getMessage(), 0, 1000),
        ]);
    }
}
