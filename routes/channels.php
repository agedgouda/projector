<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/**
 * Super-admins can open any organization or project, so they may listen to its live updates
 * too. The role has team_id = null, so the team context is cleared before checking it.
 */
$isSuperAdmin = function (User $user): bool {
    setPermissionsTeamId(null);
    $user->unsetRelation('roles');

    return $user->hasRole('super-admin');
};

Broadcast::channel('project.{id}', function (User $user, string $id) use ($isSuperAdmin): bool {
    $project = Project::find($id);

    return $project instanceof Project
        && ($isSuperAdmin($user) || $user->can('view', $project));
});

Broadcast::channel('organization.{id}', function (User $user, string $id) use ($isSuperAdmin): bool {
    return $isSuperAdmin($user)
        || $user->organizations()->where('organizations.id', $id)->exists();
});

Broadcast::channel('user.{id}', function (User $user, string $id): bool {
    return (int) $user->id === (int) $id;
});
