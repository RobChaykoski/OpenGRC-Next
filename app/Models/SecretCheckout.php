<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An approval-gated manual checkout of one OpenBao secret path.
 *
 * OpenGRC records the request, independent approval and a short-lived one-use
 * OpenBao token reference. The token value and the secret value are never
 * stored in OpenGRC.
 */
class SecretCheckout extends Model
{
    use HasFactory, LogsActivity;

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DENIED = 'denied';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'non_human_identity_id',
        'secret_reference',
        'requested_by',
        'approved_by',
        'status',
        'reason',
        'token_ttl_minutes',
        'decided_at',
        'authorization_expires_at',
        'issued_at',
        'token_expires_at',
        'revoked_at',
        'openbao_policy_name',
        'openbao_accessor',
        'decision_notes',
    ];

    protected $casts = [
        'token_ttl_minutes' => 'integer',
        'decided_at' => 'datetime',
        'authorization_expires_at' => 'datetime',
        'issued_at' => 'datetime',
        'token_expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'openbao_accessor' => 'encrypted',
    ];

    public function identity(): BelongsTo
    {
        return $this->belongsTo(NonHumanIdentity::class, 'non_human_identity_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(OpenBaoAuditEvent::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_REQUESTED,
            self::STATUS_APPROVED,
            self::STATUS_ISSUED,
        ]);
    }

    public function isActionable(): bool
    {
        if ($this->status !== self::STATUS_APPROVED) {
            return false;
        }

        return $this->authorization_expires_at === null || $this->authorization_expires_at->isFuture();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'status',
                'approved_by',
                'decided_at',
                'authorization_expires_at',
                'issued_at',
                'token_expires_at',
                'revoked_at',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
