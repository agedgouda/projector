<?php

namespace App\Http\Middleware;

use App\Models\Client;
use App\Models\Organization;
use App\Models\PendingImport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     */
    protected $rootView = 'app';

    /**
     * How long the active organization's usage counts are reused (see membershipFor()).
     */
    public const MEMBERSHIP_CACHE_SECONDS = 60;

    /**
     * Determines the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $isSuperAdmin = false;
        $roles = [];
        $organizations = [];
        $favoriteProjects = [];

        if ($user) {
            // Check super-admin against global (null) context since the role has team_id = null
            setPermissionsTeamId(null);
            $user->unsetRelation('roles');
            $isSuperAdmin = $user->hasRole('super-admin');

            $queryOrgId = null;
            $activeOrgId = null;

            foreach (['query' => $request->query('org'), 'session' => $request->session()->get('active_org_id'), 'cookie' => $request->cookie('last_org_id')] as $source => $candidateOrgId) {
                if ($this->canUseOrganization($user, $isSuperAdmin, $candidateOrgId)) {
                    $activeOrgId = $candidateOrgId;
                    $queryOrgId = $source === 'query' ? $candidateOrgId : null;
                    break;
                }
            }

            $activeOrgId ??= $user->organizations->first()?->id;

            // An explicit ?org= switch (e.g. the header org picker) needs to persist beyond
            // this one request — otherwise session('active_org_id'), which outranks the
            // cookie, keeps whatever org was active before and the switch appears to "undo
            // itself" the moment you navigate to a page that doesn't also pass ?org=.
            if ($queryOrgId) {
                $request->session()->put('active_org_id', $queryOrgId);
                cookie()->queue(cookie()->forever('last_org_id', $queryOrgId));
            }

            setPermissionsTeamId($activeOrgId);

            if ($isSuperAdmin) {
                $roles = ['super-admin'];
            } else {
                $orgRole = $user->organizations->firstWhere('id', $activeOrgId)?->pivot?->role;

                if ($orgRole) {
                    $roles = [$orgRole];
                }
            }

            // The props below are closures so Inertia skips them on partial reloads that don't
            // ask for them (deferred props, tab refreshes); they still load on every full visit.
            // Eager-loading media is one extra query total (not per-org), keeping the org
            // switcher's logos affordable.
            $organizations = fn (): array => Organization::accessibleBy($user)->orderBy('name')->with('media')->get(['id', 'name'])
                ->map(fn (Organization $org) => ['id' => $org->id, 'name' => $org->name, 'logo_url' => $org->logo_url])
                ->toArray();

            // Spans every org the user belongs to (not scoped to $activeOrgId) — starring is
            // meant to jump straight to a project regardless of which org is currently active,
            // so this list (and the sidebar it feeds) must not disappear when switching orgs.
            $favoriteProjects = fn (): array => $user->favoriteProjects()
                ->orderBy('name')
                ->with(['media', 'parent.media'])
                ->get()
                ->map(fn (Project $project) => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'logo_url' => $project->logo_url,
                ])
                ->toArray();
        }

        $impersonatorId = $request->session()->get('impersonator_id');
        $impersonator = is_int($impersonatorId) ? User::find($impersonatorId) : null;

        $activeOrgId = getPermissionsTeamId();

        $orgMembership = fn (): ?array => $user && is_string($activeOrgId)
            ? $this->membershipFor($activeOrgId)
            : null;

        // Same "org-admin, project-lead, or super-admin" gate ImportWizardController::index()
        // filters its manageable-projects list by before counting pending imports — for those
        // roles every project in the active org is manageable, so this counts directly against
        // the org rather than re-deriving the same per-project role check ImportWizardController
        // does (identical result there, since every project shares the one active org). Shared
        // globally (not just on the Import Wizard page) since the sidebar badge that reads this
        // renders on every page.
        $pendingImportsCount = fn (): int => $user && $activeOrgId && ($isSuperAdmin || array_intersect($roles, ['org-admin', 'project-lead']) !== [])
            ? PendingImport::whereHas(
                'project.client',
                fn ($query) => $query->where('organization_id', $activeOrgId)
            )->count()
            : 0;

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'name' => $user->name,
                    'email' => $user->email,
                    'timezone' => $user->timezone,
                    'is_super' => $isSuperAdmin,
                    'roles' => $roles,
                    'organizations' => $user->organizations->map(fn (Organization $organization): string => $organization->id)->values(),
                    'clients' => $user->clients->map(fn (Client $client): string => $client->id)->values(),
                ] : null,
                'active_org_id' => $activeOrgId,
                'impersonating' => $impersonator ? ['id' => $impersonator->id, 'name' => $impersonator->name] : null,
            ],
            'organizations' => $organizations,
            'favoriteProjects' => $favoriteProjects,
            'demo' => $user?->isDemo() ? ['expires_at' => $user->demo_expires_at?->toIso8601String()] : null,
            'orgMembership' => $orgMembership,
            'pendingImportsCount' => $pendingImportsCount,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'aiResults' => fn () => $request->session()->get('aiResults'),
                'newClientId' => $request->session()->get('newClientId'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'session' => [
                'lifetime_minutes' => Config::integer('session.lifetime'),
            ],
        ];
    }

    /**
     * The active organization's tier, settings, limits and usage for the sidebar and upgrade
     * prompts. Tier and settings are read fresh; the usage counts take several aggregate queries,
     * so they are cached for MEMBERSHIP_CACHE_SECONDS per organization. What's shown can lag
     * that long behind a new project or user, but the limits themselves are enforced separately
     * by MembershipGuard.
     *
     * @return array<string, mixed>|null
     */
    private function membershipFor(string $organizationId): ?array
    {
        $org = Organization::find($organizationId);

        if (! $org) {
            return null;
        }

        $limits = $org->tierLimits();

        /** @var array{users: int, clients: int, projects: int, ai_docs: int, transcription_seconds: int} $usage */
        $usage = Cache::remember(
            Organization::usageCacheKey($org->id),
            self::MEMBERSHIP_CACHE_SECONDS,
            fn (): array => [
                'users' => $org->currentUserCount(),
                'clients' => $org->currentClientCount(),
                'projects' => $org->currentProjectCount(),
                'ai_docs' => $org->currentMonthAiUsage(),
                'transcription_seconds' => $org->currentMonthTranscriptionSeconds(),
            ],
        );

        $transcriptionSecondsLimit = $org->transcriptionSecondsLimit($usage['users']);
        $transcriptionLimitMessage = $transcriptionSecondsLimit !== null && $usage['transcription_seconds'] >= $transcriptionSecondsLimit
            ? $org->transcriptionLimitMessage()
            : null;

        return [
            'tier' => $org->membership_tier,
            'tier_label' => $org->tierLabel(),
            'uses_external_due_dates' => $org->uses_external_due_dates,
            'uses_task_start_dates' => $org->uses_task_start_dates,
            'limits' => $limits,
            'usage' => [
                'users' => $usage['users'],
                'clients' => $usage['clients'],
                'projects' => $usage['projects'],
                'ai_docs_this_month' => $usage['ai_docs'],
                'transcription_seconds_this_month' => $usage['transcription_seconds'],
                'transcription_seconds_limit' => $transcriptionSecondsLimit,
            ],
            'at_limit' => [
                'users' => $limits['users'] !== null && $usage['users'] >= $limits['users'],
                'clients' => $limits['clients'] !== null && $usage['clients'] >= $limits['clients'],
                'projects' => $limits['projects'] !== null && $usage['projects'] >= $limits['projects'],
                'ai_docs' => $limits['ai_docs_per_month'] !== null && $usage['ai_docs'] >= $limits['ai_docs_per_month'],
                'transcription' => $transcriptionLimitMessage !== null,
            ],
            // Shown in place of Start Capture / the upload row once the month's pooled
            // transcription allowance is used up — see Organization::transcriptionLimitMessage().
            'transcription_limit_message' => $transcriptionLimitMessage,
        ];
    }

    /**
     * Whether $orgId (from ?org=, the session or the cookie) may become the active org: one the
     * user belongs to, or any existing org for a super-admin. Anything else is ignored, so a
     * hand-edited ?org= or a cookie left over from a removed membership can't switch into it.
     *
     * @phpstan-assert-if-true string $orgId
     */
    private function canUseOrganization(User $user, bool $isSuperAdmin, mixed $orgId): bool
    {
        if (! is_string($orgId) || ! Str::isUuid($orgId)) {
            return false;
        }

        return $isSuperAdmin
            ? Organization::query()->whereKey($orgId)->exists()
            : $user->organizations->contains('id', $orgId);
    }
}
