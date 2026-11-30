<?php

namespace App\Models;

use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptSource;
use Database\Factories\TranscriptConnectionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One meeting notetaker (Fathom, …) pushing finished meetings into one project by webhook. The
 * ingest URL carries a random token whose sha256 is token_hash; the raw token is only ever shown
 * inside that URL, which Projector registers with the vendor itself.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property TranscriptSource $source
 * @property string $token_hash
 * @property string $signing_secret
 * @property string|null $api_key
 * @property string|null $vendor_webhook_id
 * @property TranscriptContentPreference $content_preference
 * @property int|null $created_by_user_id
 * @property Carbon|null $last_received_at
 * @property Organization $organization
 * @property Project $project
 * @property User|null $createdBy
 */
class TranscriptConnection extends Model
{
    /** @use HasFactory<TranscriptConnectionFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'organization_id',
        'project_id',
        'source',
        'token_hash',
        'signing_secret',
        'api_key',
        'vendor_webhook_id',
        'content_preference',
        'created_by_user_id',
        'last_received_at',
    ];

    protected $hidden = [
        'token_hash',
        'signing_secret',
        'api_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => TranscriptSource::class,
            'content_preference' => TranscriptContentPreference::class,
            'signing_secret' => 'encrypted',
            'api_key' => 'encrypted',
            'last_received_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<TranscriptDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(TranscriptDelivery::class);
    }
}
