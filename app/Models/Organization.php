<?php

namespace App\Models;

use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property-read int $users_count
 * @property-read int $invitations_count
 * @property-read int $clients_count
 * @property OrganizationUser $pivot
 * @property array<string, mixed>|null $llm_config
 * @property array<string, mixed>|null $vector_config
 * @property array<string, mixed>|null $meeting_config
 */
class Organization extends Model implements HasMedia
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasUuids, InteractsWithMedia;

    /**
     * Every config key applyDriverConfig() can override, restored to the system default first.
     */
    private const AI_DRIVER_CONFIG_KEYS = [
        'services.llm_driver',
        'services.vector_driver',
        'services.openai',
        'services.gemini',
        'services.ollama',
    ];

    const TIER_FREE = 'free';

    const TIER_PRO = 'pro';

    const TIER_FRIENDS_FAMILY = 'friends_family';

    /** The temporary organizations the public demo creates (see App\Services\Demo\DemoSandbox). */
    const TIER_DEMO = 'demo';

    /**
     * transcription_hours_per_user is audio Projector transcribes itself (AssemblyAI) per month,
     * pooled across the organization — see transcriptionSecondsLimit(). Meet/Zoom's own
     * transcripts cost nothing and never count.
     *
     * @var array<string, array{users: ?int, clients: ?int, projects: ?int, ai_docs_per_month: ?int, transcription_hours_per_user: ?int}>
     */
    const TIER_LIMITS = [
        self::TIER_FREE => [
            'users' => 1,
            'clients' => 1,
            'projects' => 1,
            'ai_docs_per_month' => 10,
            'transcription_hours_per_user' => 5,
        ],
        self::TIER_PRO => [
            'users' => null,
            'clients' => null,
            'projects' => null,
            'ai_docs_per_month' => 100,
            'transcription_hours_per_user' => 20,
        ],
        self::TIER_FRIENDS_FAMILY => [
            'users' => null,
            'clients' => null,
            'projects' => null,
            'ai_docs_per_month' => null,
            'transcription_hours_per_user' => null,
        ],
        self::TIER_DEMO => [
            'users' => null,
            'clients' => null,
            'projects' => null,
            'ai_docs_per_month' => 15,
            'transcription_hours_per_user' => 1,
        ],
    ];

    protected $fillable = [
        'name', 'slug', 'normalized_name', 'website',
        'membership_tier', 'planned_user_count',
        'llm_driver', 'llm_config', 'vector_driver', 'vector_config',
        'meeting_provider', 'meeting_config',
        'uses_external_due_dates', 'uses_task_start_dates',
    ];

    protected function casts(): array
    {
        return [
            'llm_config' => 'encrypted:array',
            'vector_config' => 'encrypted:array',
            'meeting_config' => 'encrypted:array',
            'uses_external_due_dates' => 'boolean',
            'uses_task_start_dates' => 'boolean',
        ];
    }

    protected static function boot()
    {
        parent::boot();

        // Use 'saving' to handle both Create and Update automatically
        static::saving(function ($organization) {
            if ($organization->isDirty('name')) {
                $organization->slug = Str::slug($organization->name);
                $organization->normalized_name = self::normalize($organization->name);
            }
        });
    }

    /**
     * Centralized logic to update LLM/Vector configurations.
     * This handles merging existing keys if the new ones are empty.
     */
    /**
     * @param  array<string, mixed>  $input
     */
    public function fillConfiguration(string $type, ?string $driver, array $input): void
    {
        $driverField = "{$type}_driver";
        $configField = "{$type}_config";

        // Logic for 'same' driver or null drivers
        if (! $driver || $driver === 'same') {
            $this->{$driverField} = ($driver === 'same') ? 'same' : null;
            $this->{$configField} = null;

            return;
        }

        $existing = $this->{$configField} ?? [];

        // Merge input with existing data (specifically for the 'key')
        $newConfig = [
            'model' => $input['model'] ?? ($existing['model'] ?? null),
            'host' => $input['host'] ?? ($existing['host'] ?? null),
            'key' => ! empty($input['key']) ? $input['key'] : ($existing['key'] ?? null),
        ];

        $this->{$driverField} = $driver;
        $this->{$configField} = array_filter($newConfig, fn ($v) => ! is_null($v) && $v !== '');
    }

    /**
     * Scope to filter organizations based on user role.
     *
     * @param  Builder<Organization>  $query
     * @return Builder<Organization>
     */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $user->hasRole('super-admin')
            ? $query
            : $query->whereHas('users', fn ($q) => $q->where('users.id', $user->id));
    }

    /**
     * Duplicate Prevention Logic
     */
    public static function normalize(string $name): string
    {
        $name = strtolower($name);
        $suffixes = [' inc', ' corp', ' ltd', ' limited', ' llc', ' incorporated'];
        $clean = str_replace($suffixes, '', $name);

        return Str::slug(trim($clean));
    }

    /**
     * Override the global AI driver config with this organization's stored settings. Resolve
     * LlmDriver/VectorDriver (or any service built on them) from the container after this, not
     * through a job's handle() signature — those are built before handle() runs.
     */
    public function applyDriverConfig(): void
    {
        // Queue workers (Horizon) reset scoped instances between jobs but never config, and some
        // jobs/commands apply several organizations in turn — so start from the system defaults
        // every time, or one organization's driver and key would carry over to the next.
        config(self::systemAiDriverDefaults());

        if ($this->llm_driver) {
            $driver = $this->llm_driver;
            $config = $this->llm_config ?? [];

            config(['services.llm_driver' => $driver]);

            if (! empty($config['key'])) {
                config(["services.{$driver}.key" => $config['key']]);
            }
            if (! empty($config['model'])) {
                config(["services.{$driver}.model" => $config['model']]);
            }
            if (! empty($config['host'])) {
                config(["services.{$driver}.host" => $config['host']]);
            }
        }

        if ($this->vector_driver) {
            config(['services.vector_driver' => $this->vector_driver]);

            // 'same' reuses the LLM driver's config — no extra overrides needed
            if ($this->vector_driver !== 'same') {
                $config = $this->vector_config ?? [];

                if (! empty($config['key'])) {
                    config(["services.{$this->vector_driver}.embed_key" => $config['key']]);
                }
                if (! empty($config['model'])) {
                    $embedModelKey = $this->vector_driver === 'ollama' ? 'embedding_model' : 'embed_model';
                    config(["services.{$this->vector_driver}.{$embedModelKey}" => $config['model']]);
                }
                if (! empty($config['host'])) {
                    config(["services.{$this->vector_driver}.embed_host" => $config['host']]);
                }
            }
        }
    }

    /**
     * The AI driver config as it stood before any organization overrode it, captured on the
     * first call in this app instance. Nothing else writes these keys, so that first snapshot
     * is the system default (a fresh one per Octane request, since Octane sandboxes both the
     * container and config per request).
     *
     * @return array<string, mixed>
     */
    private static function systemAiDriverDefaults(): array
    {
        $binding = 'organization.ai_driver_defaults';

        if (! app()->bound($binding)) {
            app()->instance($binding, collect(self::AI_DRIVER_CONFIG_KEYS)
                ->mapWithKeys(fn (string $key): array => [$key => config($key)])
                ->all());
        }

        /** @var array<string, mixed> */
        return app($binding);
    }

    /**
     * Put the AI driver config back to the system defaults, if any organization has overridden it
     * in this app instance. Run before every queued job (see AppServiceProvider), so a job that
     * never calls applyDriverConfig() still can't inherit the previous job's organization.
     */
    public static function restoreSystemAiDriverDefaults(): void
    {
        if (app()->bound('organization.ai_driver_defaults')) {
            config(self::systemAiDriverDefaults());
        }
    }

    /* --- UI Helpers --- */

    /**
     * @return array{model: mixed, host: mixed, has_key: bool}
     */
    public function llmConfigForForm(): array
    {
        $config = $this->llm_config ?? [];

        return [
            'model' => $config['model'] ?? '',
            'host' => $config['host'] ?? '',
            'has_key' => ! empty($config['key']),
        ];
    }

    /**
     * @return array{model: mixed, host: mixed, has_key: bool}
     */
    public function vectorConfigForForm(): array
    {
        $config = $this->vector_config ?? [];

        return [
            'model' => $config['model'] ?? '',
            'host' => $config['host'] ?? '',
            'has_key' => ! empty($config['key']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function meetingConfigForForm(): array
    {
        $config = $this->meeting_config ?? [];

        return [
            // Zoom / Teams
            'account_id' => $config['account_id'] ?? '',
            'tenant_id' => $config['tenant_id'] ?? '',
            'client_id' => $config['client_id'] ?? '',
            'has_client_secret' => ! empty($config['client_secret']),
            // Google Meet (service account)
            'service_account_email' => $config['service_account_email'] ?? '',
            'impersonate_email' => $config['impersonate_email'] ?? '',
            'has_private_key' => ! empty($config['private_key']),
            // Slack
            'has_bot_token' => ! empty($config['bot_token']),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function fillMeetingConfiguration(?string $provider, array $input): void
    {
        if (! $provider) {
            $this->meeting_provider = null;
            $this->meeting_config = null;

            return;
        }

        $existing = $this->meeting_config ?? [];

        $newConfig = [
            // Zoom / Teams
            'account_id' => $input['account_id'] ?? ($existing['account_id'] ?? null),
            'tenant_id' => $input['tenant_id'] ?? ($existing['tenant_id'] ?? null),
            'client_id' => $input['client_id'] ?? ($existing['client_id'] ?? null),
            'client_secret' => ! empty($input['client_secret']) ? $input['client_secret'] : ($existing['client_secret'] ?? null),
            // Google Meet
            'service_account_email' => $input['service_account_email'] ?? ($existing['service_account_email'] ?? null),
            'impersonate_email' => $input['impersonate_email'] ?? ($existing['impersonate_email'] ?? null),
            'private_key' => ! empty($input['private_key']) ? $input['private_key'] : ($existing['private_key'] ?? null),
            // Slack
            'bot_token' => ! empty($input['bot_token']) ? $input['bot_token'] : ($existing['bot_token'] ?? null),
        ];

        $this->meeting_provider = $provider;
        $this->meeting_config = array_filter($newConfig, fn ($v) => ! is_null($v) && $v !== '');
    }

    /* --- Membership --- */

    /**
     * Cache key for this organization's usage counts (see HandleInertiaRequests::membershipFor()).
     */
    public static function usageCacheKey(string $organizationId): string
    {
        return "org_usage:{$organizationId}";
    }

    /**
     * Drops the cached usage counts after a project, client or AI usage entry is added or
     * removed, so the sidebar's counts and limit prompts update on the next page.
     */
    public static function forgetUsage(?string $organizationId): void
    {
        if ($organizationId !== null) {
            Cache::forget(self::usageCacheKey($organizationId));
        }
    }

    /**
     * @return array{users: int|null, clients: int|null, projects: int|null, ai_docs_per_month: int|null, transcription_hours_per_user: int|null}
     */
    public function tierLimits(): array
    {
        return self::TIER_LIMITS[$this->membership_tier] ?? self::TIER_LIMITS[self::TIER_FREE];
    }

    public function tierLabel(): string
    {
        return match ($this->membership_tier) {
            self::TIER_PRO => 'Pro',
            self::TIER_FRIENDS_FAMILY => 'Friends & Family',
            self::TIER_DEMO => 'Demo',
            default => 'Free',
        };
    }

    public function currentMonthAiUsage(): int
    {
        return AiUsageLog::where('organization_id', $this->id)
            ->where('type', 'llm')
            ->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->count();
    }

    public function currentMonthTranscriptionSeconds(): int
    {
        return (int) AiUsageLog::where('organization_id', $this->id)
            ->where('type', 'transcription')
            ->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->sum('audio_seconds');
    }

    /**
     * The month's pooled transcription allowance — the tier's hours per user times the
     * organization's members (at least one) — or null when the tier has no limit.
     */
    public function transcriptionSecondsLimit(?int $userCount = null): ?int
    {
        $hoursPerUser = $this->tierLimits()['transcription_hours_per_user'];

        if ($hoursPerUser === null) {
            return null;
        }

        return $hoursPerUser * 3600 * max(1, $userCount ?? $this->currentUserCount());
    }

    /**
     * Why a new recording can't be transcribed right now, or null when it can. Checked before
     * transcription work starts (a recording-only meeting's download, a file upload, Start
     * Capture) — a recording already captured is always transcribed, even if it runs past the
     * allowance.
     */
    public function transcriptionLimitMessage(): ?string
    {
        $limitSeconds = $this->transcriptionSecondsLimit();

        if ($limitSeconds === null || $this->currentMonthTranscriptionSeconds() < $limitSeconds) {
            return null;
        }

        if ($this->membership_tier === self::TIER_DEMO) {
            return "You've used all the transcription included in the demo. Start a free trial to keep going.";
        }

        $hours = intdiv($limitSeconds, 3600);

        return 'Your organization has used all '.$hours.' '.($hours === 1 ? 'hour' : 'hours')
            .' of recording transcription included this month. It resets on '
            .Carbon::now()->addMonthNoOverflow()->startOfMonth()->format('F j').'.';
    }

    public function currentUserCount(): int
    {
        return $this->users()->count();
    }

    public function currentClientCount(): int
    {
        return $this->clients()->count();
    }

    public function currentProjectCount(): int
    {
        return Project::whereHas('client', fn ($q) => $q->where('organization_id', $this->id))->count();
    }

    /**
     * @return array{users: bool, clients: bool, projects: bool, ai_docs: bool, transcription: bool}
     */
    public function atLimits(): array
    {
        $limits = $this->tierLimits();

        return [
            'users' => $limits['users'] !== null && $this->currentUserCount() >= $limits['users'],
            'clients' => $limits['clients'] !== null && $this->currentClientCount() >= $limits['clients'],
            'projects' => $limits['projects'] !== null && $this->currentProjectCount() >= $limits['projects'],
            'ai_docs' => $limits['ai_docs_per_month'] !== null && $this->currentMonthAiUsage() >= $limits['ai_docs_per_month'],
            'transcription' => $this->transcriptionLimitMessage() !== null,
        ];
    }

    /* --- Media --- */

    public function getLogoUrlAttribute(): ?string
    {
        $url = $this->getFirstMediaUrl('logo');

        return $url !== '' ? $url : null;
    }

    public function getPdfHeaderUrlAttribute(): ?string
    {
        $url = $this->getFirstMediaUrl('pdf_header');

        return $url !== '' ? $url : null;
    }

    public function getPdfFooterUrlAttribute(): ?string
    {
        $url = $this->getFirstMediaUrl('pdf_footer');

        return $url !== '' ? $url : null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);

        $this->addMediaCollection('pdf_header')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);

        $this->addMediaCollection('pdf_footer')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
    }

    /* --- Relationships --- */

    /**
     * @return BelongsToMany<User, $this, OrganizationUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(OrganizationUser::class)->withPivot('role')->withTimestamps();
    }

    /**
     * Transformations this organization has turned off in its Transformation Library (see
     * AiTemplate::scopeEnabledForOrganization()).
     *
     * @return BelongsToMany<AiTemplate, $this>
     */
    public function disabledAiTemplates(): BelongsToMany
    {
        return $this->belongsToMany(AiTemplate::class, 'organization_disabled_ai_templates')->withTimestamps();
    }

    /**
     * @return HasMany<Client, $this>
     */
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /**
     * This org's own document type definitions — not the global/shared catalog (organization_id
     * null), which is queried separately. Not yet read anywhere — the "expand" step of migrating
     * document_schema off JSON.
     *
     * @return HasMany<DocumentTypeDefinition, $this>
     */
    public function documentTypeDefinitions(): HasMany
    {
        return $this->hasMany(DocumentTypeDefinition::class)->orderBy('order');
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class);
    }

    /**
     * @return HasMany<OrgDocument, $this>
     */
    public function orgDocuments(): HasMany
    {
        return $this->hasMany(OrgDocument::class);
    }

    /**
     * @return HasMany<DismissedOrgRecording, $this>
     */
    public function dismissedRecordings(): HasMany
    {
        return $this->hasMany(DismissedOrgRecording::class, 'organization_id');
    }

    /**
     * @return HasOne<SlackWorkspace, $this>
     */
    public function slackWorkspace(): HasOne
    {
        return $this->hasOne(SlackWorkspace::class);
    }

    /**
     * @return HasOne<DropboxWorkspace, $this>
     */
    public function dropboxWorkspace(): HasOne
    {
        return $this->hasOne(DropboxWorkspace::class);
    }

    /**
     * @return HasMany<TranscriptConnection, $this>
     */
    public function transcriptConnections(): HasMany
    {
        return $this->hasMany(TranscriptConnection::class);
    }
}
