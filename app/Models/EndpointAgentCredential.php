<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A short-lived, device-bound opaque agent access credential. Only the keyed
 * HMAC digest is stored; the plaintext token is shown once at issue/renewal.
 *
 * @property int $id
 * @property int $endpoint_device_id
 * @property array<int, string> $abilities
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_used_at
 */
class EndpointAgentCredential extends Model
{
    use LogsActivity;

    protected $fillable = [
        'endpoint_device_id',
        'token_hash',
        'abilities',
        'expires_at',
        'revoked_at',
        'rotated_from_id',
        'last_used_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'abilities' => 'array',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<EndpointDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(EndpointDevice::class, 'endpoint_device_id');
    }

    public function isUsable(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->revoked_at === null && $this->expires_at !== null && $now->lt($this->expires_at);
    }

    public function hasAbility(string $ability): bool
    {
        return in_array($ability, $this->abilities ?? [], true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['endpoint_device_id', 'expires_at', 'revoked_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
