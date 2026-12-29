<?php

namespace App\Models;

use App\Enums\EvidenceSourceHealth;
use App\Enums\EvidenceSourceType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A read-only source of machine evidence (ADR 0009).
 *
 * Credentials live in the encrypted `configuration` attribute. They must never
 * be logged, serialised into evidence payloads, or returned to the browser.
 */
class EvidenceSource extends Model
{
    use LogsActivity;

    protected $fillable = [
        'name',
        'type',
        'enabled',
        'configuration',
        'schedule',
        'last_run_at',
        'last_attempt_at',
        'last_successful_at',
        'health_status',
        'owner_id',
    ];

    protected $casts = [
        'type' => EvidenceSourceType::class,
        'enabled' => 'boolean',
        'configuration' => 'encrypted:array',
        'last_run_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'last_successful_at' => 'datetime',
        'health_status' => EvidenceSourceHealth::class,
    ];

    /**
     * Record a completed collection attempt. A partial run with failed records
     * is degraded, not healthy; a connector exception is handled separately.
     */
    public function recordCollectionSuccess(int $failed = 0): void
    {
        $now = now();

        $this->forceFill([
            'last_run_at' => $now,
            'last_attempt_at' => $now,
            'last_successful_at' => $now,
            'health_status' => $failed > 0 ? EvidenceSourceHealth::Degraded : EvidenceSourceHealth::Healthy,
        ])->save();
    }

    public function recordCollectionFailure(): void
    {
        $this->forceFill([
            'last_attempt_at' => now(),
            'health_status' => EvidenceSourceHealth::Unhealthy,
        ])->save();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(EvidenceJob::class, 'source_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(EvidenceRecord::class, 'source_id');
    }

    public function validationRules(): HasMany
    {
        return $this->hasMany(ControlValidationRule::class, 'source_id');
    }

    /**
     * Operator-configured base URL. Validated by the connector before use; a
     * source must never fetch a URL supplied by an untrusted caller (SSRF).
     */
    public function baseUrl(): ?string
    {
        $value = $this->configuration['base_url'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->enabled;
    }

    /**
     * Merge a submitted configuration over the stored one without erasing a
     * secret the form deliberately left blank.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $submitted
     * @return array<string, mixed>
     */
    public static function mergeConfiguration(array $existing, array $submitted): array
    {
        foreach (['password', 'token', 'patching_password', 'key', 'secret'] as $secret) {
            if (blank($submitted[$secret] ?? null)) {
                $submitted[$secret] = $existing[$secret] ?? null;
            }
        }

        return array_merge($existing, $submitted);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'type', 'enabled', 'schedule'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
