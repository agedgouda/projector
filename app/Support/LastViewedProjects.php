<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Remembers the last project page a user viewed in each organization, so switching back to an
 * organization returns to that organization's project instead of the one viewed most recently
 * anywhere. Kept as a JSON map of organization id to project id in one encrypted cookie.
 */
class LastViewedProjects
{
    public const COOKIE = 'last_project_ids';

    /**
     * The single-project cookie this replaced, still read so people keep their place after the
     * change until they next open a project.
     */
    public const LEGACY_COOKIE = 'last_project_id';

    /**
     * Enough for anyone's organizations; stops the cookie growing without bound.
     */
    public const MAX_ORGANIZATIONS = 50;

    /**
     * The project last viewed in this organization, if any. The caller still has to check the
     * project is visible, active and in this organization: the legacy cookie isn't per org.
     */
    public static function forOrganization(Request $request, string $organizationId): ?string
    {
        $projectId = self::all($request)[$organizationId] ?? $request->cookie(self::LEGACY_COOKIE);

        return is_string($projectId) && $projectId !== '' ? $projectId : null;
    }

    public static function remember(Request $request, string $organizationId, string $projectId): void
    {
        $projectIds = self::all($request);
        unset($projectIds[$organizationId]);
        $projectIds[$organizationId] = $projectId;

        $projectIds = array_slice($projectIds, -self::MAX_ORGANIZATIONS, preserve_keys: true);

        cookie()->queue(cookie()->forever(self::COOKIE, (string) json_encode($projectIds)));
    }

    /**
     * @return array<string, string>
     */
    private static function all(Request $request): array
    {
        $cookie = $request->cookie(self::COOKIE);
        $decoded = is_string($cookie) ? json_decode($cookie, true) : null;

        if (! is_array($decoded)) {
            return [];
        }

        $projectIds = [];

        foreach ($decoded as $organizationId => $projectId) {
            if (is_string($projectId) && $projectId !== '') {
                $projectIds[(string) $organizationId] = $projectId;
            }
        }

        return $projectIds;
    }
}
