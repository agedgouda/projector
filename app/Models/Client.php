<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property Organization|null $organization
 * @property string $organization_id
 * @property bool $inactive
 * @property string|null $industry
 * @property Collection<int, Project> $projects
 */
class Client extends Model implements HasMedia
{
    use HasUuids, InteractsWithMedia;

    /**
     * Keeps the organization's cached usage counts current (see Organization::forgetUsage()).
     */
    protected static function booted(): void
    {
        static::created(fn (Client $client) => Organization::forgetUsage($client->organization_id));
        static::deleted(fn (Client $client) => Organization::forgetUsage($client->organization_id));
    }

    protected $fillable = [
        'organization_id',
        'company_name',
        'contact_name',
        'contact_phone',
        'email',
        'industry',
        'inactive',
    ];

    protected function casts(): array
    {
        return [
            'inactive' => 'boolean',
        ];
    }

    protected $keyType = 'string';

    public $incrementing = false;

    public function getLogoUrlAttribute(): ?string
    {
        $url = $this->getFirstMediaUrl('logo');

        return $url !== '' ? $url : null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
    }

    /**
     * Get the organization that owns the client.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Direct user associations (useful for Consultants or specific project access)
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /**
     * Scope: Visibility logic for the new Hierarchy
     *
     * @param  Builder<Client>  $query
     * @return Builder<Client>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        // 1. Global Super Admin sees everything across all orgs
        if ($user->hasRole('super-admin')) {
            return $query;
        }

        // 2. Organization Visibility
        // Any org user (org-admin, project-lead, team-member, etc.) sees all clients
        // belonging to the current organization context.
        return $query->where('organization_id', getPermissionsTeamId());
    }
}
