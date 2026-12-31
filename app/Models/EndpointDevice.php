<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A managed endpoint device bound to one client/asset with pinned hybrid
 * Ed25519 + ML-DSA-65 public keys.
 *
 * @property int $id
 * @property string $client_id
 * @property string $asset_identifier
 * @property string $alg
 * @property string $status
 * @property Carbon $enrolled_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $revoked_at
 */
class EndpointDevice extends Model
{
    use LogsActivity;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'client_id',
        'asset_identifier',
        'hostname',
        'os',
        'os_version',
        'arch',
        'alg',
        'ed25519_public_key',
        'mldsa65_public_key',
        'status',
        'enrolled_at',
        'last_seen_at',
        'revoked_at',
        'revoke_reason',
    ];

    protected $hidden = [
        'ed25519_public_key',
        'mldsa65_public_key',
    ];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function credentials(): HasMany
    {
        return $this->hasMany(EndpointAgentCredential::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->revoked_at === null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['client_id', 'asset_identifier', 'hostname', 'os', 'alg', 'status', 'revoked_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
