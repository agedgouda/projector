<?php

namespace App\Http\Controllers;

use App\Contracts\LlmDriver;
use App\Http\Requests\ProjectRequest;
use App\Jobs\EvaluateProjectDescription;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentTypeDefinition;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\MeetingTranscriptService;
use App\Services\MembershipGuard;
use App\Services\Reports\CalendarExportBuilder;
use App\Support\LastViewedProjects;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectController extends Controller
{
    /** @var list<string> */
    private const PROJECT_TABS = ['tasks', 'reports', 'calendar', 'hierarchy', 'recordings'];

    public function create(Request $request): InertiaResponse
    {
        Gate::authorize('create', Project::class);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $orgId = $request->cookie('last_org_id') ?? getPermissionsTeamId();
        $orgId = is_string($orgId) ? $orgId : null;

        $clients = $user->newCollection([$user])->availableClients($orgId);

        $visibleProjects = Project::visibleTo($user, $orgId)->get();

        $parentProjectId = $request->query('parent_project', '');
        $parentProject = $parentProjectId
            ? $visibleProjects->firstWhere('id', $parentProjectId)
            : null;

        $clientName = $request->query('client', '');
        $preselectedClient = $parentProject
            ? $clients->first(fn ($c) => $c->id === $parentProject->client_id)
            : ($clientName
                ? $clients->first(fn ($c) => strcasecmp($c->company_name, $clientName) === 0)
                : null);

        return inertia('Projects/Create', [
            'clients' => $clients,
            'initialName' => $request->query('name', ''),
            'preselectedClient' => $preselectedClient?->only('id', 'company_name'),
            'parentProject' => $parentProject?->only('id', 'name', 'client_id'),
            'backUrl' => $request->query('back', ''),
        ]);
    }

    public function index(Request $request): InertiaResponse
    {
        Gate::authorize('viewAny', Project::class);

        $orgId = $request->query('org') ?? $request->cookie('last_org_id') ?? getPermissionsTeamId();
        $orgId = is_string($orgId) || is_int($orgId) ? (string) $orgId : null;

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        // Security: If not a Super-Admin and not assigned to any organization, deny.
        if (! $user->hasRole('super-admin') && $user->organizations()->doesntExist()) {
            abort(404);
        }

        $projects = Project::visibleTo($user, $orgId)
            ->whereHas('client', fn ($q) => $q->where('inactive', false))
            ->latest()
            ->with(['media', 'parent.media'])
            ->get()
            ->withSummary()
            ->map(fn (Project $p) => array_merge($p->toArray(), ['logo_url' => $p->logo_url]));

        return inertia('Projects/Index', [
            'projects' => $projects,
            'clients' => $user->newCollection([$user])->availableClients($orgId),
        ]);
    }

    public function show(Project $project, Request $request, MeetingTranscriptService $service): InertiaResponse
    {
        Gate::authorize('view', $project);

        $user = auth()->user();

        if (! $user) {
            abort(401);
        }

        // 1. Get projects using your custom collection
        $projects = Project::visibleTo($user)->where('inactive', false)->latest()->with(['media', 'parent.media'])->get()->withSwitcherContext()
            ->map(fn (Project $p) => array_merge($p->toArray(), ['logo_url' => $p->logo_url]));

        if ($projects->isEmpty()) {
            return Inertia::render('Dashboard/AccessPending', [
                'user' => $user,
                'message' => 'There are no projects available.',
            ]);
        }

        // 3. Extract clients from the user's own collection
        // (Assuming your User model uses the UserCollection)
        $clients = $user->newCollection([$user])->availableClients();

        $tab = $this->resolveActiveTab($request);

        $organization = $project->client?->organization;
        abort_unless($organization instanceof Organization, 404);

        setPermissionsTeamId(null);
        $user->unsetRelation('roles');
        $isSuperAdmin = $user->hasRole('super-admin');
        setPermissionsTeamId($organization->id);

        $orgRole = $user->roleInOrganization($organization->id);
        $canManageTranscripts = $isSuperAdmin || in_array($orgRole, ['org-admin', 'project-lead']);

        $taskTypes = array_values($project->documentTypeCatalog()
            ->filter(fn (DocumentTypeDefinition $definition) => $definition->is_task)
            ->keys()
            ->all());

        // Load documents (with all needed relationships) before calling
        // getKanbanDocuments(), so it uses the already-loaded collection instead
        // of lazy-loading documents without eager-loaded relationships.
        $project->load([
            // Comments are left out: the task sheet fetches a task's comments when it opens.
            'documents' => fn (HasMany $q) => $this->selectDocumentColumns($q, $taskTypes)
                ->with(['creator', 'editor', 'assignee', 'pendingAssignee', 'lastAiTemplate:id,name', 'categories'])
                ->latest(),
            'media',
            'parent.media',
            'parent.categories',
            'lifecycleTemplate.lifecycleSteps',
            'currentLifecycleStep',
            'kanbanColumns',
            'categories',
            // Populates the assignee filter on the Reports tab's task search form
            // (see resources/js/components/reports/TaskSearchForm.vue) — same
            // merged users+invitations list used by the document assignee picker.
            'client.organization.users',
            'client.organization.invitations',
        ]);
        $project->withResolvedFamilyCategories();

        $kanbanData = [(string) $project->id => $project->getKanbanDocuments()];

        // The board above keeps its tasks' text; the page's own document list doesn't need any.
        $project->documents->each(fn (Document $document) => $document->makeHidden('content'));

        LastViewedProjects::remember($request, (string) $organization->id, (string) $project->id);
        cookie()->queue(cookie()->forever('last_active_tab', $tab));
        cookie()->queue(cookie()->forever('last_org_id', (string) $organization->id));

        return Inertia::render('Projects/Show', [
            'projects' => $projects,
            'currentProject' => array_merge($project->toArray(), ['logo_url' => $project->logo_url]),
            'kanbanData' => $kanbanData,
            'calendarItems' => Inertia::defer(function () use ($project, $taskTypes) {
                $calendarDocuments = fn (HasMany $q) => $this->selectDocumentColumns($q, [])
                    ->whereIn('type', [...$taskTypes, 'event'])
                    ->addSelect('documents.content')
                    ->with('categories');

                return $project->load(['documents' => $calendarDocuments, 'children.documents' => $calendarDocuments])->calendarItems();
            }),
            'activeTab' => $tab,
            'clients' => $clients,
            'documentTypeCatalog' => $project->documentTypeCatalog()->values(),
            'canManageTranscripts' => $canManageTranscripts,
            'canManageProject' => Gate::allows('update', $project),
            'readDocumentIds' => $user->readDocuments()->where('documents.project_id', $project->id)->pluck('documents.id'),
            'meetingProvider' => $organization->meeting_provider,
            'googlePickerConfigured' => filled(config('services.google.client_id'))
                && filled(config('services.google.client_secret'))
                && filled(config('services.google.api_key'))
                && filled(config('services.google.app_id')),
            'googleApiKey' => config('services.google.api_key'),
            'googleAppId' => config('services.google.app_id'),
            /**
             * Optional rather than deferred: it calls the meeting provider's API, so it is only
             * fetched when the Recordings tab asks for it, not after every project page load.
             * The provider's list is cached (see MeetingTranscriptService::listRecordings());
             * the "Check for New Recordings" button sends X-Refresh-Recordings to skip that.
             */
            'recordingsData' => Inertia::optional(function () use ($project, $service, $organization, $canManageTranscripts, $request) {
                $importedIds = $project->documents()
                    ->whereNotNull('metadata->recording_id')
                    ->get(['metadata'])
                    ->pluck('metadata.recording_id')
                    ->filter()
                    ->values();

                $crossProjectImportedIds = Document::whereNotNull('metadata->recording_id')
                    ->where('project_id', '!=', $project->id)
                    ->get(['metadata'])
                    ->pluck('metadata.recording_id')
                    ->filter()
                    ->diff($importedIds)
                    ->values();

                $dismissedIds = $project->dismissedRecordings()->pluck('recording_id');

                $recordings = [];
                $providerError = null;

                if ($organization->meeting_provider) {
                    try {
                        $all = $service->listRecordings(
                            $organization,
                            now()->subDays(30),
                            fresh: $request->hasHeader('X-Refresh-Recordings'),
                        );
                        $recordings = array_values(array_filter(
                            $all,
                            fn ($r) => ! $dismissedIds->contains($r['id'])
                        ));
                    } catch (\Throwable $e) {
                        $providerError = $e->getMessage();
                    }
                }

                return [
                    'recordings' => $recordings,
                    'importedIds' => $importedIds,
                    'crossProjectImportedIds' => $crossProjectImportedIds,
                    'providerError' => $providerError,
                    'canManage' => $canManageTranscripts,
                ];
            }),
        ]);
    }

    /**
     * The documents table's columns, minus embedding and content, read from the database once
     * per worker. Under Octane this static lives as long as the worker, which is restarted on
     * every deploy, after migrations have run, so the list can't go stale.
     *
     * @var list<string>|null
     */
    private static ?array $documentColumns = null;

    /**
     * @return list<string>
     */
    private static function documentColumns(): array
    {
        return self::$documentColumns ??= array_map(
            fn (string $column) => 'documents.'.$column,
            array_values(array_diff(Schema::getColumnListing('documents'), ['embedding', 'content'])),
        );
    }

    /**
     * Every document column except the search embedding (never sent to the browser, and large),
     * with `content` read only for task types — the board shows task text, while other documents'
     * text (transcripts and the like) is only shown on their own page.
     *
     * @param  HasMany<Document, Project>  $query
     * @param  list<string>  $taskTypes
     * @return HasMany<Document, Project>
     */
    private function selectDocumentColumns(HasMany $query, array $taskTypes): HasMany
    {
        $query->select(self::documentColumns());

        if ($taskTypes !== []) {
            $placeholders = implode(', ', array_fill(0, count($taskTypes), '?'));
            $query->selectRaw("case when documents.type in ({$placeholders}) then documents.content end as content", $taskTypes);
        }

        return $query;
    }

    /**
     * The calendar export's filters as the on-screen calendar sends them: sub-projects hidden
     * (?hidden_subprojects[]=...), tags (?tags[]=..., "none" for untagged), and the Tasks/Events
     * toggle (?show_tasks=&show_events=, each defaulting to true so a bare export link shows
     * everything).
     *
     * @return Collection<int, array{
     *     id: string, name: string|null, content: string|null, type: string, is_task: bool,
     *     project_id: string, project_name: string, is_subproject: bool,
     *     due_at: string|null, external_due_at: string|null, start_at: string|null, task_status: string,
     *     categories: array<int, array{id: string, name: string, color: string}>
     * }>
     */
    private function calendarExportItems(Request $request, Project $project): Collection
    {
        return $this->calendars()->items(
            $project,
            array_map('strval', (array) $request->query('hidden_subprojects', [])),
            array_map('strval', (array) $request->query('tags', [])),
            $request->boolean('show_tasks', true),
            $request->boolean('show_events', true),
        );
    }

    private function calendars(): CalendarExportBuilder
    {
        return app(CalendarExportBuilder::class);
    }

    /**
     * Export the project's calendar (due-date items, including visible sub-projects, from the
     * current month onward — not just the month currently shown on screen, but not past months
     * either, see CalendarExportBuilder::items()) as a branded, calendar-styled PDF matching the
     * on-screen calendar, months stacked vertically one after another rather than paginated per
     * month.
     */
    public function exportCalendarPdf(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        $contents = $this->calendars()->pdfContents($project, $this->calendarExportItems($request, $project));

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->calendars()->filename($project, 'pdf').'"',
        ]);
    }

    /**
     * Export the project's entire calendar (visible sub-projects, tags, and Tasks/Events
     * toggle all respected, past months excluded — see CalendarExportBuilder::items()), as a
     * flat Date/Title/Tags CSV, one row per item, rather than a day-grid layout.
     */
    public function exportCalendarCsv(Request $request, Project $project): StreamedResponse
    {
        Gate::authorize('view', $project);

        $contents = $this->calendars()->csvContents($project, $this->calendarExportItems($request, $project));
        $filename = $this->calendars()->filename($project, 'csv');

        return response()->stream(function () use ($contents) {
            echo $contents;
        }, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Export the project's entire calendar (visible sub-projects, tags, and Tasks/Events
     * toggle all respected, past months excluded — see CalendarExportBuilder::items()), as a
     * flat Date/Title/Tags Excel workbook, one row per item, rather than a day-grid layout.
     */
    public function exportCalendarExcel(Request $request, Project $project): StreamedResponse
    {
        Gate::authorize('view', $project);

        $contents = $this->calendars()->excelContents($project, $this->calendarExportItems($request, $project));

        return response()->streamDownload(function () use ($contents) {
            echo $contents;
        }, $this->calendars()->filename($project, 'xlsx'), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Store a newly created project.
     * Uses ProjectRequest to handle context-switching and authorization.
     */
    public function store(ProjectRequest $request): RedirectResponse|JsonResponse
    {
        $request->validate([
            'logo' => ['nullable', 'image', 'mimes:jpeg,png,webp,gif', 'max:5120'],
        ]);

        try {
            // Validation and Authorization already handled by ProjectRequest
            // But we'll call Gate::authorize here to ensure the standard 403 flow

            Gate::authorize('create', Project::class);

            $orgId = getPermissionsTeamId();
            $org = Organization::find($orgId);
            if ($org && ($block = MembershipGuard::check($org, 'projects'))) {
                return $block;
            }

            $validated = $request->validated();

            $project = Project::create($validated);

            if ($request->hasFile('logo')) {
                $project->addMediaFromRequest('logo')->toMediaCollection('logo');
            }

            // The frontend already evaluates description quality before submitting (see
            // ProjectEntryForm.vue's pre-submission check) — only fall back to the async
            // job when that didn't happen, so the badge doesn't need a later page refresh.
            if (! empty($project->description) && empty($validated['description_quality'])) {
                EvaluateProjectDescription::dispatch($project);
            }

            return redirect()->back()->with('success', 'Project successfully created.');

        } catch (\Exception $e) {
            \Log::error('[ProjectController] Store failed', [
                'error' => $e->getMessage(),
                'trace' => substr($e->getTraceAsString(), 0, 300),
            ]);
            throw $e;
        }
    }

    public function update(ProjectRequest $request, Project $project): RedirectResponse
    {
        try {
            Gate::authorize('update', $project);

            $validated = $request->validated();

            $descriptionChanged = array_key_exists('description', $validated) && $validated['description'] !== $project->description;

            // The frontend already evaluates description quality before submitting (see
            // ProjectEntryForm.vue's pre-submission check) — only fall back to the async
            // job when that didn't happen, so the badge doesn't need a later page refresh.
            $hasFreshQuality = $descriptionChanged && ! empty($validated['description_quality']);

            if ($descriptionChanged) {
                $validated['description_quality'] = $hasFreshQuality ? $validated['description_quality'] : null;
            } else {
                // The form always sends this field, but it's only meaningful when the
                // description actually changed — otherwise leave the stored value alone.
                unset($validated['description_quality']);
            }

            $project->update($validated);

            if ($descriptionChanged && ! $hasFreshQuality) {
                EvaluateProjectDescription::dispatch($project);
            }

            return redirect()->back()->with('success', 'Project updated successfully.');

        } catch (AuthorizationException $e) {

            \Log::error('[ControllerDebug] Authorization Failed', [
                'user_id' => auth()->id(),
                'project_org_id' => $project->organization_id, // Hits our new accessor
                'active_team_id' => getPermissionsTeamId(),
            ]);
            throw $e;
        }
    }

    public function destroy(Project $project): RedirectResponse
    {
        setPermissionsTeamId($project->organization_id);

        Gate::authorize('delete', $project);

        if ($project->children()->exists()) {
            return back()->with('error', 'This project has sub-projects and cannot be deleted. Remove or reassign its sub-projects first.');
        }

        $project->delete();
        $message = 'Project was successfully deleted.';

        $redirectTo = request()->get('redirect_to');
        if (is_string($redirectTo) && str_starts_with($redirectTo, '/') && ! str_starts_with($redirectTo, '//')) {
            return redirect($redirectTo)->with('success', $message);
        }

        return redirect()->route('dashboard')->with('success', $message);
    }

    public function reactivate(Project $project): RedirectResponse
    {
        setPermissionsTeamId($project->organization_id);
        Gate::authorize('update', $project);

        $project->update(['inactive' => false]);

        $project->client?->update(['inactive' => false]);

        return back()->with('success', 'Project reactivated.');
    }

    public function storeDocument(Request $request, Project $project): RedirectResponse
    {
        setPermissionsTeamId($project->organization_id);

        Gate::authorize('update', $project);

        $validated = $request->validate([
            'name' => 'required|string',
            'type' => 'required|string',
            'content' => 'required|string',
        ]);

        $project->documents()->create($validated);

        return back()->with('success', 'Document added and indexed.');
    }

    public function evaluateDescription(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'description' => 'required|string|min:1',
            'client_id' => 'required|exists:clients,id',
        ]);

        $client = Client::findOrFail((string) $validated['client_id']);
        $client->organization?->applyDriverConfig();

        /** @var LlmDriver $llmDriver */
        $llmDriver = app(LlmDriver::class);

        $systemPrompt = 'You evaluate project descriptions to determine if they provide useful context for AI document generation. Set "title" to exactly "good" if the description conveys what the project is, who it is for, or what it aims to achieve — even a short, specific description qualifies. Set "title" to exactly "vague" only if the description is so generic that an AI could not meaningfully tailor output to it (e.g. "A project", "Internal tool", "New website"). When vague, use the "criteria" array to list 2-3 short, actionable suggestions for what the user could add to improve it — write them as helpful prompts, not criticisms. Use the content field for a one-sentence explanation.';
        $userPrompt = "Evaluate this project description: \"{$validated['description']}\"\n\nCRITICAL: You must return a JSON array. Each object in the array MUST use exactly these keys: \"title\", \"content\", and \"criteria\".";

        try {
            $result = $llmDriver->call($systemPrompt, $userPrompt);

            if (($result['status'] ?? '') !== 'success' || empty($result['content'])) {
                return response()->json(['quality' => 'good', 'suggestions' => []]);
            }

            $item = $result['content'][0];
            $verdict = strtolower(trim($item['title'] ?? ''));
            $quality = in_array($verdict, ['good', 'vague']) ? $verdict : 'good';
            $suggestions = $quality === 'vague' ? ($item['criteria'] ?? []) : [];

            return response()->json(['quality' => $quality, 'suggestions' => $suggestions]);
        } catch (\Throwable) {
            return response()->json(['quality' => 'good', 'suggestions' => []]);
        }
    }

    /**
     * The requested tab (query string, then the remembered cookie), but only when it names a real
     * tab — an unknown value would render no panel at all, and would otherwise be remembered in
     * the cookie and blank every later project visit too.
     */
    private function resolveActiveTab(Request $request): string
    {
        foreach ([$request->query('tab'), $request->cookie('last_active_tab')] as $candidate) {
            if (is_string($candidate) && in_array($candidate, self::PROJECT_TABS, true)) {
                return $candidate;
            }
        }

        return 'tasks';
    }
}
