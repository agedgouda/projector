<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Collections\UserCollection;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Collection<int, Organization> $organizations
 * @property string|null $avatar
 * @property Carbon|null $demo_expires_at
 * @property GoogleOauthToken|null $googleOauthToken
 */
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'timezone',
        'privacy_policy_accepted_at',
        'terms_accepted_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    protected $appends = ['name'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'privacy_policy_accepted_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'demo_expires_at' => 'datetime',
        ];
    }

    /**
     * A temporary account from the public demo (see App\Services\Demo\DemoSandbox).
     */
    public function isDemo(): bool
    {
        return $this->demo_expires_at !== null;
    }

    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /**
     * The timezone to interpret "local time" in for this user (e.g. the Slack daily digest's
     * send hour) — falls back to UTC for a user who has never set one, rather than treating a
     * null timezone as an error case callers need to handle themselves.
     */
    public function effectiveTimezone(): string
    {
        return $this->timezone ?? 'UTC';
    }

    /**
     * @return BelongsToMany<Client, $this>
     */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class)->withTimestamps();
    }

    /**
     * @return HasMany<Document, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Document::class, 'assignee_id');
    }

    /**
     * @return HasOne<GoogleOauthToken, $this>
     */
    public function googleOauthToken(): HasOne
    {
        return $this->hasOne(GoogleOauthToken::class);
    }

    /**
     * @return HasMany<SlackUserIdentity, $this>
     */
    public function slackIdentities(): HasMany
    {
        return $this->hasMany(SlackUserIdentity::class);
    }

    public function getAvatarAttribute(): ?string
    {
        return null;
    }

    /**
     * @return BelongsToMany<Organization, $this, OrganizationUser>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->using(OrganizationUser::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Projects this user has starred for quick access from the sidebar — spans every
     * organization the user belongs to (not scoped to whichever org is currently active),
     * since favoriting is meant to let a user jump straight to a project regardless of
     * which org context they're presently in.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function favoriteProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'favorite_project')->withTimestamps();
    }

    /**
     * Documents this user has opened at least once — backs the per-user unread dot on an
     * async-imported transcript (Document::readers() is the inverse side).
     *
     * @return BelongsToMany<Document, $this>
     */
    public function readDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'document_reads')->withTimestamps();
    }

    /**
     * Check if user is an admin of a specific organization.
     */
    public function isOrgAdmin(string $organizationId): bool
    {
        return $this->organizations()
            ->where('organizations.id', $organizationId)
            ->wherePivot('role', 'org-admin')
            ->exists();
    }

    /**
     * Get the user's role within a specific organization.
     */
    public function roleInOrganization(string $organizationId): ?string
    {
        $org = $this->organizations()->where('organizations.id', $organizationId)->first();
        /** @var OrganizationUser|null $pivot */
        $pivot = $org?->pivot;

        return $pivot?->role;
    }

    /**
     * @param  array<int|string, User>  $models
     *
     * @phpstan-ignore method.childReturnType
     */
    public function newCollection(array $models = []): UserCollection
    {
        return new UserCollection($models);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeInOrganization(Builder $query, string $organizationId): Builder
    {
        return $query->whereHas('organizations', function ($q) use ($organizationId) {
            $q->where('organizations.id', $organizationId);
        });
    }

    /**
     * Get the current active organization for the user.
     *
     * @return BelongsToMany<Organization, $this>
     */
    public function activeOrganization(): BelongsToMany
    {
        // This allows us to eager load the specific organization we care about
        return $this->belongsToMany(Organization::class)
            ->where('organizations.id', getPermissionsTeamId());
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeAddableToOrganization(Builder $query, Organization $organization): Builder
    {
        // We filter out super-admins and existing members of the current org
        return $query->whereDoesntHave('roles', fn ($q) => $q->where('name', 'super-admin'))
            ->whereDoesntHave('organizations', fn ($q) => $q->where('organizations.id', $organization->id));
    }

    /**
     * Users who belong to at least one organization where $admin is an org-admin — the only
     * people an org-admin may pull into another organization via "Add User", so one tenant's
     * member list is never exposed to another tenant's admin.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeInOrganizationsAdministeredBy($query, User $admin)
    {
        $administeredOrganizationIds = $admin->organizations()
            ->wherePivot('role', 'org-admin')
            ->pluck('organizations.id');

        return $query->whereHas('organizations', fn ($q) => $q->whereIn('organizations.id', $administeredOrganizationIds));
    }
}
