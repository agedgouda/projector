<?php

namespace App\Services\Email;

use App\Models\Category;
use App\Models\Document;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\Project;
use App\Models\User;
use App\Services\Ai\TextExtractionService;
use App\Services\TaskListImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Turns an email into a task and keeps emails on tasks as a paper trail. Uses the same extraction
 * call and field helpers as CreateTaskFromSlackCommand.
 *
 * @phpstan-import-type ParsedEmail from EmailFileParser
 */
class EmailTaskCreator
{
    /**
     * Enough for a long thread while keeping the AI request bounded; the stored email is never cut.
     */
    private const MAX_AI_CHARACTERS = 30000;

    private const EXTRACTION_RULE = <<<'RULE'
        The entire source text is one email, possibly with earlier messages quoted below it.
        Extract exactly one record: the task the newest message asks for, using the quoted
        messages only as context.
        - name: a short, clear title for the work to be done (not just the email's subject).
        - description: what needs doing, with the relevant details from the email.
        - assignee: the one person on the "Known people" list below who should do the work.
          Prefer someone the email asks by name to do it, then someone who agrees in the thread
          to do it. The sender is asking for the work, so choose them only if they say they will
          do it themselves. Output that person's email address exactly as listed, or null if
          there is no single clear match.
        - due_at: the due date, if one is given. Resolve relative dates ("Friday", "tomorrow")
          from the date the email was sent. Otherwise null.
        - priority: "low", "medium", or "high" if urgency language is used, else null.
        - tag: the exact name of a tag from the "Known tags" list below if one clearly applies,
          else null.
        - task_status, start_date and predecessor: null.
        RULE;

    public function __construct(
        private readonly TaskListImportService $importService,
        private readonly EmailFileParser $parser,
    ) {}

    /**
     * @param  ParsedEmail  $email
     */
    public function createTask(Project $project, User $user, array $email, string $raw): Document
    {
        $project->loadMissing('client.organization.users', 'client.organization.invitations', 'kanbanColumns');
        $organization = $project->client?->organization;
        $categories = $project->familyCategories();
        $record = $this->extract($organization, $categories, $email);

        $name = mb_substr(trim($record['name'] ?? '') ?: $email['subject'], 0, 255);
        $description = trim($record['description'] ?? '') ?: $name;
        $defaultColumn = $project->kanbanColumns->first();
        $status = $defaultColumn !== null ? $defaultColumn->key : 'todo';
        $assignee = $this->resolveAssignee($organization, $record['assignee'] ?? null, $email);
        $tag = $this->importService->resolveTag($record['tag'] ?? null, $categories);

        return DB::transaction(function () use ($project, $user, $email, $raw, $record, $name, $description, $status, $assignee, $tag): Document {
            $document = $project->documents()->make();
            // See ImportTaskList::importTasks() for why status/task_status are set together.
            $document->forceFill([
                'type' => 'task',
                'name' => $name,
                'content' => '<p>'.nl2br(e($description), false).'</p>',
                'priority' => $this->importService->normalizePriority($record['priority'] ?? ''),
                'status' => $status,
                'task_status' => $status,
                'due_at' => $this->importService->parseDate($record['due_at'] ?? ''),
                'assignee_id' => $assignee['assignee_id'],
                'pending_assignee_invitation_id' => $assignee['pending_assignee_invitation_id'],
                'creator_id' => $user->id,
                'metadata' => ['created_from' => 'email'],
            ]);
            $document->save();

            if ($tag !== null) {
                $document->categories()->sync([$tag->id]);
            }

            $this->attach($document, $email, $raw);

            $sender = $email['from'][0]['name'] ?: $email['from'][0]['email'];
            $document->comments()->create([
                'user_id' => $user->id,
                'body' => '<p>'.e("Task created from the email \"{$email['subject']}\" from {$sender}.").'</p>',
            ]);

            return $document;
        });
    }

    /**
     * Adds an email to a task's trail, keeping the original file.
     *
     * @param  ParsedEmail  $email
     */
    public function attach(Document $document, array $email, string $raw): Media
    {
        $alreadyAttached = $email['message_id'] !== '' && $document->media()
            ->where('collection_name', Document::EMAILS_COLLECTION)
            ->where('custom_properties->message_id', $email['message_id'])
            ->exists();

        if ($alreadyAttached) {
            throw ValidationException::withMessages(['file' => 'This email is already on this task.']);
        }

        return $document->addMediaFromString($raw)
            ->usingName(mb_substr($email['subject'], 0, 255))
            ->usingFileName($this->parser->isOutlook($raw) ? 'email.msg' : 'email.eml')
            ->withCustomProperties($email)
            ->toMediaCollection(Document::EMAILS_COLLECTION);
    }

    /**
     * A failed extraction still leaves a usable task, named after the email's subject.
     *
     * @param  Collection<int, Category>  $categories
     * @param  ParsedEmail  $email
     * @return array<string, string|null>
     */
    private function extract(?Organization $organization, Collection $categories, array $email): array
    {
        $organization?->applyDriverConfig();

        try {
            $result = app(TextExtractionService::class)->extract(
                $this->sourceText($email),
                'task',
                self::EXTRACTION_RULE.$this->rosterSection($organization).$this->tagsSection($categories),
                $organization?->id,
            );

            return $result['records'][0] ?? [];
        } catch (Throwable $e) {
            Log::warning('Email task extraction failed, falling back to the subject', ['message' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * The person the AI picked, or else the only organization member the email was addressed to.
     *
     * @param  ParsedEmail  $email
     * @return array{assignee_id: int|null, pending_assignee_invitation_id: int|null}
     */
    private function resolveAssignee(?Organization $organization, ?string $picked, array $email): array
    {
        $unassigned = ['assignee_id' => null, 'pending_assignee_invitation_id' => null];

        if ($organization === null) {
            return $unassigned;
        }

        $resolve = fn (?string $person): array => $this->importService->resolveAssignee($person, $organization->users, $organization->invitations);

        $assignee = $resolve($picked);
        if ($assignee !== $unassigned) {
            return $assignee;
        }

        $members = collect($email['to'])
            ->map(fn (array $recipient): array => $resolve($recipient['email'] ?: $recipient['name']))
            ->filter(fn (array $match): bool => $match !== $unassigned)
            ->unique()
            ->values();

        return $members->count() === 1 ? $members[0] : $unassigned;
    }

    /**
     * @param  ParsedEmail  $email
     */
    private function sourceText(array $email): string
    {
        $people = fn (array $addresses): string => collect($addresses)
            ->map(fn (array $address): string => $address['email'] === '' ? $address['name'] : trim("{$address['name']} <{$address['email']}>"))
            ->implode(', ');

        return implode("\n", [
            'From: '.$people($email['from']),
            'To: '.$people($email['to']),
            'Cc: '.$people($email['cc']),
            'Sent: '.($email['sent_at'] ?? 'unknown'),
            'Subject: '.$email['subject'],
            '',
            mb_substr($email['text'], 0, self::MAX_AI_CHARACTERS),
        ]);
    }

    private function rosterSection(?Organization $organization): string
    {
        if ($organization === null) {
            return '';
        }

        $people = [];

        foreach ($organization->users as $user) {
            /** @var User $user */
            $people[] = "- {$user->name}: {$user->email}";
        }

        foreach ($organization->invitations as $invitation) {
            /** @var OrganizationInvitation $invitation */
            $people[] = '- '.trim("{$invitation->first_name} {$invitation->last_name}").": {$invitation->email}";
        }

        return $people === [] ? '' : "\n\nKnown people who can be assigned tasks on this project:\n".implode("\n", array_unique($people));
    }

    /**
     * @param  Collection<int, Category>  $categories
     */
    private function tagsSection(Collection $categories): string
    {
        return $categories->isEmpty()
            ? ''
            : "\n\nKnown tags for this project:\n".$categories->map(fn (Category $category): string => "- {$category->name}")->implode("\n");
    }
}
