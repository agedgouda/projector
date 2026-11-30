<?php

namespace App\Services;

use App\Enums\CustomPromptMode;
use App\Jobs\ImportMeetingTranscript;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;

class IntakeImportService
{
    public function __construct(private readonly DocumentImportFinalizer $finalizer) {}

    /**
     * Creates an intake document from any source — a picked meeting recording, a picked
     * Google Doc, or an uploaded file — and routes it through the one pipeline the
     * Transcripts tab itself has always used: ImportMeetingTranscript fills in the content
     * (fetching it from the meeting provider when $recordingId is given, or using $content
     * directly when it was already extracted synchronously), then hands off to
     * ProcessDocumentAI. DocumentImportFinalizer decides where every source ends up redirected
     * — straight to the eventual Meeting Notes document, pre-created as a placeholder when the
     * AI template is configured single_output, so the user watches it generate live instead of
     * staying on the page they imported from.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function import(
        Project $project,
        string $title,
        ?string $recordingId,
        ?string $content,
        ?string $customPrompt,
        ?CustomPromptMode $customPromptMode,
        array $metadata,
    ): RedirectResponse {
        $result = $this->createIntake($project, $title, $recordingId, $content, $customPrompt, $customPromptMode, $metadata);

        return redirect()
            ->route('projects.documents.show', [$project, $result->target])
            ->with('success', $result->message);
    }

    /**
     * The redirect-free core of import(), for callers with no browser waiting on a response
     * (e.g. IngestWebhookTranscript). $creatorId stands in for the authenticated user that
     * Document's creating hook would otherwise fill creator_id from.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function createIntake(
        Project $project,
        string $title,
        ?string $recordingId,
        ?string $content,
        ?string $customPrompt,
        ?CustomPromptMode $customPromptMode,
        array $metadata,
        ?int $creatorId = null,
    ): ImportFinalizeResult {
        // Create a placeholder document immediately so the UI can track progress. Use
        // processed_at = now() temporarily to prevent the DocumentObserver from dispatching
        // ProcessDocumentAI before the content above has actually been filled in.
        $attributes = [
            'type' => config('workflow.intake_key'),
            'name' => $title,
            'content' => '',
            'processed_at' => now(),
            'metadata' => $metadata,
            'custom_prompt' => $customPrompt,
            'custom_prompt_mode' => filled($customPrompt) ? $customPromptMode : null,
        ];

        if ($creatorId !== null) {
            $attributes['creator_id'] = $creatorId;
        }

        $document = $project->documents()->create($attributes);

        ImportMeetingTranscript::dispatch($document, $recordingId, $content);

        return $this->finalizer->finalize($project, $document);
    }
}
