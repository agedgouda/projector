<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskEmailRequest;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\Email\EmailFileParser;
use App\Services\Email\EmailTaskCreator;
use App\Services\MembershipGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Creates tasks from emails and serves the emails kept on a task. Everyone who can see the
 * project can read them.
 */
class TaskEmailController extends Controller
{
    public function __construct(
        private readonly EmailFileParser $parser,
        private readonly EmailTaskCreator $creator,
    ) {}

    public function createTask(StoreTaskEmailRequest $request, Project $project): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', [Document::class, $project]);

        $organization = $project->client?->organization;
        if ($organization !== null && ($block = MembershipGuard::check($organization, 'ai_docs'))) {
            return $block;
        }

        /** @var User $user */
        $user = $request->user();
        $raw = $request->rawEmail();
        $document = $this->creator->createTask($project, $user, $this->parser->parse($raw), $raw);

        return response()->json($project->kanbanDocument(Document::query()->findOrFail($document->id)), 201);
    }

    public function index(Project $project, Document $document): JsonResponse
    {
        Gate::authorize('view', $project);
        abort_if($document->project_id !== $project->id, 404);

        return $this->emailList($project, $document);
    }

    public function store(StoreTaskEmailRequest $request, Project $project, Document $document): JsonResponse
    {
        Gate::authorize('update', $document);
        abort_if($document->project_id !== $project->id, 404);

        $raw = $request->rawEmail();
        $this->creator->attach($document, $this->parser->parse($raw), $raw);

        return $this->emailList($project, $document);
    }

    public function download(Project $project, Document $document, int $email): StreamedResponse
    {
        $media = $this->authorizedEmail($project, $document, $email);

        return Storage::disk($media->disk)->download(
            $media->getPathRelativeToRoot(),
            (Str::slug($media->name) ?: 'email').'.'.pathinfo($media->file_name, PATHINFO_EXTENSION),
            ['Content-Type' => 'application/octet-stream'],
        );
    }

    public function attachment(Project $project, Document $document, int $email, int $index): StreamedResponse
    {
        $media = $this->authorizedEmail($project, $document, $email);
        $raw = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
        abort_if($raw === null, 404);

        $attachment = $this->parser->attachment($raw, $index);
        abort_if($attachment === null, 404);

        return response()->streamDownload(function () use ($attachment): void {
            echo $attachment['content'];
        }, $attachment['name'], ['Content-Type' => 'application/octet-stream']);
    }

    private function authorizedEmail(Project $project, Document $document, int $email): Media
    {
        Gate::authorize('view', $project);
        abort_if($document->project_id !== $project->id, 404);

        /** @var Media */
        return $document->media()->where('collection_name', Document::EMAILS_COLLECTION)->findOrFail($email);
    }

    /**
     * The task's emails, oldest first.
     */
    private function emailList(Project $project, Document $document): JsonResponse
    {
        $emails = $document->media()
            ->where('collection_name', Document::EMAILS_COLLECTION)
            ->get()
            ->sortBy(function (Media $media): int {
                $sentAt = $media->getCustomProperty('sent_at');

                return is_string($sentAt) ? (int) strtotime($sentAt) : (int) $media->created_at?->getTimestamp();
            })
            ->map(function (Media $media) use ($project, $document): array {
                /** @var list<array{name: string, size: int}> $attachments */
                $attachments = $media->getCustomProperty('attachments', []);
                $parameters = ['project' => $project->id, 'document' => $document->id, 'email' => $media->id];

                return [
                    'id' => $media->id,
                    'subject' => $media->name,
                    'from' => $media->getCustomProperty('from', []),
                    'to' => $media->getCustomProperty('to', []),
                    'cc' => $media->getCustomProperty('cc', []),
                    'sent_at' => $media->getCustomProperty('sent_at'),
                    'text' => $media->getCustomProperty('text', ''),
                    'download_url' => route('projects.documents.emails.download', $parameters, false),
                    'attachments' => array_map(fn (array $attachment, int $index): array => [
                        ...$attachment,
                        'url' => route('projects.documents.emails.attachment', [...$parameters, 'index' => $index], false),
                    ], $attachments, array_keys($attachments)),
                ];
            })
            ->values();

        return response()->json(['emails' => $emails]);
    }
}
