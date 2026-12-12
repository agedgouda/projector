<?php

namespace App\Http\Controllers;

use App\Enums\TranscriptSource;
use App\Http\Requests\OrganizationRequest;
use App\Http\Requests\UpdateOrganizationTierRequest;
use App\Models\AiUsageLog;
use App\Models\Client;
use App\Models\DropboxFolderBinding;
use App\Models\DropboxWorkspace;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\Project;
use App\Models\SlackChannelBinding;
use App\Models\SlackWorkspace;
use App\Models\TranscriptConnection;
use App\Models\TranscriptDelivery;
use App\Models\User;
use App\Services\Dropbox\DropboxApiClient;
use App\Services\MembershipGuard;
use App\Services\Slack\SlackChannelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        // 1. Fetch available organizations using the 'accessibleBy' scope
        $organizations = Organization::accessibleBy($user)->get();

        // 2. Handle empty states (Super-admin vs Member)
        if ($organizations->isEmpty()) {
            return $user->hasRole('super-admin')
                ? Inertia::render('Organizations/Create')
                : Inertia::render('Organizations/AccessPending');
        }

        // 3. Resolve the Current Org (Query > Session > Cookie > First Available) — same
        // priority order as HandleInertiaRequests, so the header org picker and this page
        // never disagree about which org is "current."
        $orgId = $request->query('org')
            ?? $request->session()->get('active_org_id')
            ?? $request->cookie('last_org_id');
        $currentOrg = $organizations->firstWhere('id', $orgId) ?? $organizations->first();
        $currentOrg->load('media');

        // 4. Set the Spatie context BEFORE checking the Policy
        setPermissionsTeamId($currentOrg->id);

        // 5. Verify the user has permission to view this specific organization
        Gate::authorize('view', $currentOrg);

        // 6. Get members formatted for Inertia (using your existing macro/method)
        $usersRecord = User::query()
            ->whereHas('organizations', fn ($q) => $q->where('organizations.id', $currentOrg->id))
            ->with('organizations')
            ->get()
            ->forInertia();

        $members = $usersRecord[$currentOrg->name] ?? [];

        // 7. Get Addable Users using the new 'addableToOrganization' scope
        $pivotRole = $currentOrg->users()->where('users.id', $user->id)->first()?->pivot?->role;
        $canManageUsers = $user->hasRole('super-admin') || $pivotRole === 'org-admin';

        $addableUsersQuery = User::addableToOrganization($currentOrg);

        if (! $this->isSuperAdmin($user)) {
            $addableUsersQuery->inOrganizationsAdministeredBy($user);
        }

        $addableUsers = $canManageUsers
            ? $addableUsersQuery->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->avatar,
                'roles' => [],
            ])
            : collect();

        $currentOrgData = array_merge($currentOrg->makeHidden(['llm_config', 'vector_config'])->toArray(), [
            'llm_config_form' => $currentOrg->llmConfigForForm(),
            'vector_config_form' => $currentOrg->vectorConfigForForm(),
            'users' => $members,
            'can' => [
                'update' => $user->can('update', $currentOrg),
                'manage_users' => $user->can('manageUsers', $currentOrg),
                'delete' => $user->can('delete', $currentOrg),
            ],
        ]);

        // Same validity rule as InvitationController::accept() — an expired invitation with
        // tasks assigned to it still works, so it stays listed where it can be managed.
        $invitations = OrganizationInvitation::where('organization_id', $currentOrg->id)
            ->where(fn ($query) => $query->where('expires_at', '>', now())->orWhereHas('documentAssignments'))
            ->orderBy('created_at', 'desc')
            ->get(['id', 'email', 'first_name', 'last_name', 'role', 'token', 'expires_at', 'email_status', 'email_status_at', 'email_status_detail']);

        $clients = $currentOrg->clients()->with(['projects.media', 'projects.parent.media', 'media'])->get()
            ->map(fn (Client $c) => array_merge($c->toArray(), [
                'logo_url' => $c->logo_url,
                // Projects don't eager-load their own `client` — inject the one we already
                // have in hand rather than a wasteful `projects.client` eager load. Currently
                // unused by the UI (see ProjectFolio.vue), kept for parity with the data shape
                // tested in ClientProjectListDataTest.php.
                'projects' => $c->projects->map(fn (Project $p) => array_merge($p->toArray(), [
                    'logo_url' => $p->logo_url,
                    'client' => ['company_name' => $c->company_name],
                ]))->all(),
            ]));

        // The Configuration and AI Usage tabs are only for those who can change the organization
        // (org-admins, super-admins) — everyone else gets none of their data, not just a hidden tab.
        $canConfigure = $this->isSuperAdmin($user) || $user->can('update', $currentOrg);

        $usageByProject = ! $canConfigure ? collect() : AiUsageLog::query()
            ->where('organization_id', $currentOrg->id)
            ->whereIn('type', ['llm', 'transcription'])
            ->selectRaw("project_id, client_id, SUM(CASE WHEN type = 'llm' THEN 1 ELSE 0 END) as documents_processed, SUM(audio_seconds) as audio_seconds, SUM(cost_usd) as cost_usd")
            ->groupBy('project_id', 'client_id')
            ->get();

        $usageTotals = [
            'documents_processed' => $this->toInt($usageByProject->sum('documents_processed')),
            'audio_seconds' => $this->toInt($usageByProject->sum('audio_seconds')),
            'cost_usd' => $this->toFloat($usageByProject->sum('cost_usd')),
        ];

        $usageByClient = $usageByProject->groupBy('client_id')->map(fn ($rows) => [
            'documents_processed' => $this->toInt($rows->sum('documents_processed')),
            'audio_seconds' => $this->toInt($rows->sum('audio_seconds')),
            'cost_usd' => $this->toFloat($rows->sum('cost_usd')),
            'projects' => $rows->map(fn ($row) => [
                'project_id' => $row->project_id,
                'documents_processed' => $this->toInt($row->documents_processed),
                'audio_seconds' => $this->toInt($row->audio_seconds),
                'cost_usd' => $this->toFloat($row->cost_usd),
            ])->values(),
        ]);

        cookie()->queue(cookie()->forever('last_org_id', (string) $currentOrg->id));

        $slackWorkspace = $canConfigure ? $currentOrg->slackWorkspace : null;
        [$slackBindings, $slackAvailableChannels] = $this->slackChannelData($slackWorkspace, $user, $currentOrg);

        $dropboxWorkspace = $canConfigure ? $currentOrg->dropboxWorkspace : null;
        [$dropboxBindings, $dropboxAvailableFolders] = $this->dropboxFolderData($dropboxWorkspace, $currentOrg);

        return Inertia::render('Organizations/Show', [
            'currentOrg' => array_merge($currentOrg->makeHidden(['llm_config', 'vector_config', 'meeting_config'])->toArray(), [
                'logo_url' => $currentOrg->logo_url,
                'pdf_header_url' => $currentOrg->pdf_header_url,
                'pdf_footer_url' => $currentOrg->pdf_footer_url,
                'users' => $members,
                'llm_config_form' => $canConfigure ? $currentOrg->llmConfigForForm() : null,
                'vector_config_form' => $canConfigure ? $currentOrg->vectorConfigForForm() : null,
                'meeting_config_form' => $canConfigure ? $currentOrg->meetingConfigForForm() : null,
                'can' => [
                    'update' => $canConfigure,
                    'manage_users' => $user->can('manageUsers', $currentOrg),
                    'delete' => $user->can('delete', $currentOrg),
                ],
            ]),
            'users' => $addableUsers,
            'allRoles' => ['org-admin', 'project-lead', 'team-member'],
            'invitations' => $invitations,
            'clients' => $clients,
            'usageTotals' => $usageTotals,
            'usageByClient' => $usageByClient,
            'transcriptionAllowance' => $canConfigure ? [
                'used_seconds' => $currentOrg->currentMonthTranscriptionSeconds(),
                'limit_seconds' => $currentOrg->transcriptionSecondsLimit(),
            ] : null,
            'slackConnected' => (bool) $slackWorkspace,
            'slackTeamName' => $slackWorkspace?->team_name,
            'slackConfigured' => filled(config('services.slack.client_id')) && filled(config('services.slack.client_secret')) && filled(config('services.slack.signing_secret')),
            'slackBindings' => $slackBindings,
            'slackAvailableChannels' => $slackAvailableChannels,
            'slackProjects' => $slackWorkspace ? Project::visibleTo($user, $currentOrg->id)->where('inactive', false)->orderBy('name')->get(['id', 'name']) : [],
            'dropboxConnected' => (bool) $dropboxWorkspace,
            'dropboxAccountName' => $dropboxWorkspace?->account_name,
            'dropboxConfigured' => filled(config('services.dropbox.client_id')) && filled(config('services.dropbox.client_secret')),
            'dropboxBindings' => $dropboxBindings,
            'dropboxAvailableFolders' => $dropboxAvailableFolders,
            'dropboxProjects' => $dropboxWorkspace ? Project::visibleTo($user, $currentOrg->id)->where('inactive', false)->orderBy('name')->get(['id', 'name']) : [],
            'transcriptConnections' => $canConfigure ? $this->transcriptConnectionData($currentOrg) : [],
            'transcriptSources' => collect(TranscriptSource::cases())->map(fn (TranscriptSource $source) => ['value' => $source->value, 'label' => $source->label(), 'api_key_help' => $source->apiKeyHelp()])->values(),
            'transcriptSetup' => $canConfigure ? $this->transcriptSetupData($currentOrg) : null,
            'transcriptProjects' => $canConfigure ? Project::visibleTo($user, $currentOrg->id)->where('inactive', false)->orderBy('name')->get(['id', 'name']) : [],
            'status' => session('status'),
        ]);
    }

    /**
     * The channel-binding data the Configuration tab's inline Slack section needs. Kept separate
     * from index() so a Slack API failure (revoked token, Slack outage) degrades to an empty
     * channel list — with the org's existing bindings still shown — rather than a 500 on the
     * whole organization dashboard.
     *
     * @return array{0: Collection<int, array{id: string, channel_id: string, channel_name: string, project: array{id: string, name: string}}>, 1: Collection<array-key, mixed>}
     */
    private function slackChannelData(?SlackWorkspace $workspace, User $user, Organization $organization): array
    {
        if ($workspace === null) {
            return [collect(), collect()];
        }

        $bindings = $workspace->channelBindings()->with('project:id,name')->get();

        $bindingData = $bindings->map(fn (SlackChannelBinding $binding) => [
            'id' => $binding->id,
            'channel_id' => $binding->channel_id,
            'channel_name' => $binding->channel_name,
            'project' => ['id' => $binding->project->id, 'name' => $binding->project->name],
        ]);

        try {
            $boundChannelIds = $bindings->pluck('channel_id');

            $availableChannels = collect(app(SlackChannelService::class)->listChannels($workspace))
                ->reject(fn (array $channel) => $boundChannelIds->contains($channel['id']))
                ->values();
        } catch (\Throwable $e) {
            Log::warning('Failed to list Slack channels for organization dashboard', ['organization_id' => $organization->id, 'message' => $e->getMessage()]);

            $availableChannels = collect();
        }

        return [$bindingData, $availableChannels];
    }

    /**
     * The folder-binding data the Configuration tab's inline Dropbox section needs. Kept
     * separate from index() so a Dropbox API failure (revoked token, Dropbox outage) degrades to
     * an empty folder list — with the org's existing bindings still shown — rather than a 500 on
     * the whole organization dashboard, mirroring slackChannelData() exactly.
     *
     * @return array{0: Collection<int, array{id: string, folder_id: string, folder_path: string, project: array{id: string, name: string}}>, 1: Collection<array-key, mixed>}
     */
    private function dropboxFolderData(?DropboxWorkspace $workspace, Organization $organization): array
    {
        if ($workspace === null) {
            return [collect(), collect()];
        }

        $bindings = $workspace->folderBindings()->with('project:id,name')->get();

        $bindingData = $bindings->map(fn (DropboxFolderBinding $binding) => [
            'id' => $binding->id,
            'folder_id' => $binding->folder_id,
            'folder_path' => $binding->folder_path,
            'project' => ['id' => $binding->project->id, 'name' => $binding->project->name],
        ]);

        try {
            $boundFolderIds = $bindings->pluck('folder_id');

            $availableFolders = collect(app(DropboxApiClient::class)->listTopLevelFolders($workspace))
                ->reject(fn (array $folder) => $boundFolderIds->contains($folder['id']))
                ->values();
        } catch (\Throwable $e) {
            Log::warning('Failed to list Dropbox folders for organization dashboard', ['organization_id' => $organization->id, 'message' => $e->getMessage()]);

            $availableFolders = collect();
        }

        return [$bindingData, $availableFolders];
    }

    /**
     * What to paste into a notetaker Projector can't register itself with, available only on the
     * page load right after connecting (see OrganizationTranscriptConnectionsController::store()).
     *
     * @return array{source_label: string, setup_url: string|null, steps: list<string>, url: string, secret: string}|null
     */
    private function transcriptSetupData(Organization $organization): ?array
    {
        $encrypted = session('transcriptSetup');

        if (! is_string($encrypted)) {
            return null;
        }

        /** @var array{organization_id: string, source: string, url: string, secret: string} $setup */
        $setup = Crypt::decrypt($encrypted);

        if ($setup['organization_id'] !== $organization->id) {
            return null;
        }

        $source = TranscriptSource::from($setup['source']);

        return [
            'source_label' => $source->label(),
            'setup_url' => $source->setupUrl(),
            'steps' => $source->setupSteps(),
            'url' => $setup['url'],
            'secret' => $setup['secret'],
        ];
    }

    /**
     * The meeting notetaker connections the Configuration tab lists, each with its five most
     * recent deliveries so a user can see whether — and why not — a meeting arrived.
     *
     * @return array<int, array<string, mixed>>
     */
    private function transcriptConnectionData(Organization $organization): array
    {
        return $organization->transcriptConnections()
            ->with([
                'project:id,name',
                'deliveries' => fn ($query) => $query->latest()->limit(5),
            ])
            ->latest()
            ->get()
            ->map(fn (TranscriptConnection $connection) => [
                'id' => $connection->id,
                'source' => $connection->source->value,
                'source_label' => $connection->source->label(),
                'content_preference' => $connection->content_preference->value,
                'last_received_at' => $connection->last_received_at?->toIso8601String(),
                'project' => ['id' => $connection->project->id, 'name' => $connection->project->name],
                'deliveries' => $connection->deliveries->map(fn (TranscriptDelivery $delivery) => [
                    'id' => $delivery->id,
                    'title' => $delivery->title,
                    'status' => $delivery->status->value,
                    'content_kind' => $delivery->content_kind?->value,
                    'error' => $delivery->error,
                    'document_id' => $delivery->document_id,
                    'received_at' => $delivery->created_at?->toIso8601String(),
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): Response
    {
        // Typically handled via a modal, but if needed:
        return Inertia::render('Organizations/Create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(OrganizationRequest $request): RedirectResponse
    {
        $request->validate([
            'logo' => ['nullable', 'image', 'mimes:jpeg,png,webp,gif', 'max:5120'],
        ]);

        $org = Organization::create($request->validated());

        setPermissionsTeamId($org->id);

        if ($request->hasFile('logo')) {
            $org->addMediaFromRequest('logo')->toMediaCollection('logo');
        }

        return redirect()->route('organizations.index', ['org' => $org->id])
            ->with('success', 'Organization created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(Organization $organization): RedirectResponse
    {
        // Redirect to index with the org parameter to keep logic centralized
        return redirect()->route('organizations.index', ['org' => $organization->id]);
    }

    public function edit(Organization $organization): Response
    {
        Gate::authorize('update', $organization);

        $organization->load(['users', 'media']);

        return inertia('Organizations/Edit', [
            'organization' => array_merge(
                $organization->makeHidden(['llm_config', 'vector_config', 'meeting_config'])->toArray(),
                [
                    'logo_url' => $organization->logo_url,
                    'pdf_header_url' => $organization->pdf_header_url,
                    'pdf_footer_url' => $organization->pdf_footer_url,
                    'llm_config_form' => $organization->llmConfigForForm(),
                    'vector_config_form' => $organization->vectorConfigForForm(),
                    'meeting_config_form' => $organization->meetingConfigForForm(),
                ]
            ),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(OrganizationRequest $request, Organization $organization): RedirectResponse
    {
        // 1. Only fill the flat, basic attributes first
        // We exclude the config arrays from the initial fill to let the model method handle them
        $organization->fill($request->safe()->except(['llm_config', 'vector_config', 'meeting_config']));

        // 2. Explicitly pass the input arrays to the merge logic.
        // The Configuration tab now saves each section independently, so a request may
        // only carry one driver/provider's fields — only touch the ones actually submitted,
        // otherwise an unrelated section's save would null out the others.
        if ($request->has('llm_driver')) {
            $organization->fillConfiguration(
                'llm',
                $this->validatedString($request, 'llm_driver'),
                $this->validatedArray($request, 'llm_config')
            );
        }

        if ($request->has('vector_driver')) {
            $organization->fillConfiguration(
                'vector',
                $this->validatedString($request, 'vector_driver'),
                $this->validatedArray($request, 'vector_config')
            );
        }

        if ($request->has('meeting_provider')) {
            $organization->fillMeetingConfiguration(
                $this->validatedString($request, 'meeting_provider'),
                $this->validatedArray($request, 'meeting_config')
            );
        }

        // 3. Save everything
        $organization->save();

        return back()->with('success', 'Organization updated successfully.');
    }

    /**
     * An aggregate from the usage query: Postgres returns SUM() as a numeric string, or null
     * when there were no rows.
     */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @see toInt()
     */
    private function toFloat(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * A validated driver/provider name, or null when it was cleared.
     */
    private function validatedString(OrganizationRequest $request, string $key): ?string
    {
        $value = $request->validated($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A validated config section's fields, or none when it wasn't sent.
     *
     * @return array<string, mixed>
     */
    private function validatedArray(OrganizationRequest $request, string $key): array
    {
        $value = $request->validated($key);

        return is_array($value) ? $value : [];
    }

    /**
     * Add a user to the specified organization. Super-admins only.
     */
    public function addUser(Request $request, Organization $organization): RedirectResponse|JsonResponse
    {
        Gate::authorize('manageUsers', $organization);

        $request->validate(['user_id' => 'required|integer|exists:users,id']);

        $user = User::findOrFail($request->integer('user_id'));

        if ($organization->users()->where('user_id', $user->id)->exists()) {
            return back()->withErrors(['user_id' => 'User is already a member of this organization.']);
        }

        $actingUser = $request->user();
        abort_unless($actingUser instanceof User, 403);

        if (! $this->isSuperAdmin($actingUser) && ! User::whereKey($user->id)->inOrganizationsAdministeredBy($actingUser)->exists()) {
            return back()->withErrors(['user_id' => 'You can only add people who belong to another organization you administer. Use "Invite User" instead.']);
        }

        if ($block = MembershipGuard::check($organization, 'users')) {
            return $block;
        }

        $organization->users()->attach($user->id, ['role' => 'team-member']);

        return back()->with('success', 'User added to organization.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Organization $organization): RedirectResponse
    {
        // Set context to ensure proper policy evaluation
        setPermissionsTeamId($organization->id);

        // This checks OrganizationPolicy@delete (currently restricted to Super Admin)
        Gate::authorize('delete', $organization);

        $organization->delete();

        return redirect()->route('organizations.index')->with('success', 'Organization removed.');
    }

    public function adminIndex(): Response
    {
        $orgs = Organization::withCount(['users', 'clients', 'invitations'])
            ->get()
            ->map(function (Organization $org) {
                $projectCount = Project::whereHas('client', fn ($q) => $q->where('organization_id', $org->id))->count();
                $aiUsageThisMonth = $org->currentMonthAiUsage();

                $limits = $org->tierLimits();

                return [
                    'id' => $org->id,
                    'name' => $org->name,
                    'membership_tier' => $org->membership_tier,
                    'tier_label' => $org->tierLabel(),
                    'users_count' => $org->users_count + $org->invitations_count,
                    'users_denominator' => $org->planned_user_count ?? $limits['users'],
                    'clients_count' => $org->clients_count,
                    'projects_count' => $projectCount,
                    'ai_docs_this_month' => $aiUsageThisMonth,
                    'ai_docs_limit' => $limits['ai_docs_per_month'],
                    'created_at' => $org->created_at?->format('m/d/Y'),
                ];
            });

        return Inertia::render('Admin/Organizations', [
            'organizations' => $orgs,
        ]);
    }

    public function updateTier(UpdateOrganizationTierRequest $request, Organization $organization): RedirectResponse
    {
        $organization->update(['membership_tier' => $request->membership_tier]);

        return back()->with('success', 'Tier updated.');
    }

    /**
     * Checked against the global (null) team context, since the super-admin role is assigned
     * with team_id = null — same approach as HandleInertiaRequests::share(). The caller's
     * team context is restored afterward.
     */
    private function isSuperAdmin(User $user): bool
    {
        $teamId = getPermissionsTeamId();

        setPermissionsTeamId(null);
        $user->unsetRelation('roles');
        $isSuperAdmin = $user->hasRole('super-admin');

        setPermissionsTeamId($teamId);
        $user->unsetRelation('roles');

        return $isSuperAdmin;
    }
}
