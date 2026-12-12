<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\LastViewedProjects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        $lastProjectRedirect = $this->redirectToLastProject($request, $user);

        if ($lastProjectRedirect) {
            return $lastProjectRedirect;
        }

        $data = $this->buildData($request, $user);

        return $data instanceof RedirectResponse ? $data : Inertia::render('Dashboard/Index', $data);
    }

    /**
     * The cross-project board of every task, always shown here instead of redirecting to the
     * last project page viewed like index() does.
     */
    public function all(Request $request): Response|RedirectResponse
    {
        $data = $this->buildData($request, $this->authenticatedUser($request));

        return $data instanceof RedirectResponse ? $data : Inertia::render('Dashboard/Index', $data);
    }

    /**
     * Demo of dashboard redesign "option 2" (see conversation) — each project collapses into a
     * summary row instead of always showing its full board. Reuses the exact same data as
     * index() so the only difference between /dashboard and /dashboard2 is presentation, not
     * data shape; not linked from navigation.
     */
    public function demo(Request $request): Response|RedirectResponse
    {
        $data = $this->buildData($request, $this->authenticatedUser($request));

        return $data instanceof RedirectResponse ? $data : Inertia::render('Dashboard2/Index', $data);
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }

    /**
     * Sends the user back to the project page they last viewed in the organization the dashboard
     * resolves to (see LastViewedProjects; the tab is restored by ProjectController::show() from
     * its own last_active_tab cookie), as long as that project is still active and visible to them.
     */
    private function redirectToLastProject(Request $request, User $user): ?RedirectResponse
    {
        $orgId = $this->resolveOrganizationId($request, $user, $this->isSuperAdmin($user));

        if (! is_string($orgId)) {
            return null;
        }

        $lastProjectId = LastViewedProjects::forOrganization($request, $orgId);

        if ($lastProjectId === null) {
            return null;
        }

        $isLastProjectAvailable = Project::visibleTo($user, $orgId)
            ->where('inactive', false)
            ->whereKey($lastProjectId)
            ->exists();

        return $isLastProjectAvailable
            ? redirect()->route('projects.show', $lastProjectId)
            : null;
    }

    /**
     * Super-admin must be checked with null team context (the role has team_id = null). Leaves
     * the team context cleared; resolveOrganizationId() sets it again.
     */
    private function isSuperAdmin(User $user): bool
    {
        setPermissionsTeamId(null);
        $user->unsetRelation('roles');

        return $user->hasRole('super-admin');
    }

    /**
     * The organization the dashboard shows (?org=, then the last_org_id cookie, then the current
     * team), falling back to one the user belongs to, and sets it as the permissions team.
     */
    private function resolveOrganizationId(Request $request, User $user, bool $isSuperAdmin): string|RedirectResponse|null
    {
        $orgId = $this->idOrNull($request->query('org') ?? $request->cookie('last_org_id') ?? getPermissionsTeamId());

        if ($user->organizations->isEmpty() && ! $isSuperAdmin) {
            return redirect()->route('organization.setup');
        }

        if (! $isSuperAdmin && ! $user->organizations->contains('id', $orgId)) {
            $orgId = $this->idOrNull($user->organizations->first()?->id);
        }

        // Super-admins have no org memberships, so fall back to the first organization
        // that has projects, or just the first organization if none have projects.
        if ($isSuperAdmin && ! $orgId) {
            $orgId = $this->idOrNull(
                Organization::whereHas('clients.projects')->orderBy('name')->value('id')
                    ?? Organization::orderBy('name')->value('id')
            );
        }

        setPermissionsTeamId($orgId);

        return $orgId;
    }

    private function idOrNull(mixed $id): ?string
    {
        return is_string($id) || is_int($id) ? (string) $id : null;
    }

    /**
     * @return array<string, mixed>|RedirectResponse
     */
    private function buildData(Request $request, User $user): array|RedirectResponse
    {
        $isSuperAdmin = $this->isSuperAdmin($user);
        $orgId = $this->resolveOrganizationId($request, $user, $isSuperAdmin);

        if ($orgId instanceof RedirectResponse) {
            return $orgId;
        }

        $orgRole = $orgId ? $user->roleInOrganization($orgId) : null;
        $isTeamMemberOnly = ! $isSuperAdmin && $orgRole === 'team-member';

        $projects = Project::whereHas('client', fn ($q) => $q->where('organization_id', $orgId))
            ->latest()
            ->get()
            ->withDashboardContext();

        $kanbanData = $projects->asKanbanData();

        if ($isTeamMemberOnly) {
            $kanbanData = array_map(
                fn ($docs) => array_values(array_filter($docs, fn ($doc) => ($doc['assignee_id'] ?? null) == $user->id)),
                $kanbanData
            );
        }

        // Remove projects that have no tasks visible to this user.
        $kanbanData = array_filter($kanbanData, fn ($docs) => count($docs) > 0);
        $projectIdsWithTasks = array_keys($kanbanData);
        $projects = $projects->filter(fn (Project $project) => in_array((string) $project->id, $projectIdsWithTasks))->values();

        // The task sheet's reprocess option only needs to know which documents have AI-generated
        // children, not the projects' full document lists.
        $aiProcessedParentIds = Document::query()
            ->whereIn('project_id', $projects->modelKeys())
            ->whereNotNull('parent_id')
            ->distinct()
            ->pluck('parent_id');

        $projects->each(fn (Project $project) => $project->unsetRelation('documents'));

        $clients = $user->newCollection([$user])->availableClients();

        if ($orgId) {
            cookie()->queue(cookie()->forever('last_org_id', $orgId));
        }

        return [
            'projects' => $projects,
            'kanbanData' => $kanbanData,
            'aiProcessedParentIds' => $aiProcessedParentIds,
            'canViewProjectDetails' => ! $isTeamMemberOnly,
            'clients' => $clients,
            'currentOrganization' => $orgId ? Organization::find($orgId, ['id', 'name']) : null,
        ];
    }
}
