<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read int $documents_processed
 */
class AiUsageLog extends Model
{
    use HasUuids;

    /**
     * Keeps the organization's cached usage counts current (see Organization::forgetUsage()).
     */
    protected static function booted(): void
    {
        static::created(fn (AiUsageLog $log) => Organization::forgetUsage($log->organization_id));
        static::deleted(fn (AiUsageLog $log) => Organization::forgetUsage($log->organization_id));
    }

    public $timestamps = false;

    protected $fillable = [
        'organization_id',
        'membership_tier',
        'client_id',
        'project_id',
        'driver',
        'model',
        'type',
        'input_tokens',
        'output_tokens',
        'audio_seconds',
        'cost_usd',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'audio_seconds' => 'integer',
            'cost_usd' => 'decimal:6',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
