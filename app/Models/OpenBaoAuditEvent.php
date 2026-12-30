<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A metadata-only record of one OpenBao KV data-path request.
 *
 * This table never contains secret values, request bodies or raw tokens; those
 * stay in OpenBao and are HMAC-hashed in OpenBao's own audit device.
 */
class OpenBaoAuditEvent extends Model
{
    protected $table = 'openbao_audit_events';

    public const ACTOR_SERVICE = 'service';

    public const ACTOR_MANUAL_AUTHORIZED = 'manual_authorized';

    public const ACTOR_MANUAL_UNAPPROVED = 'manual_unapproved';

    public const ACTOR_BREAK_GLASS = 'break_glass';

    public const ACTOR_UNKNOWN = 'unknown';

    protected $fillable = [
        'audit_request_id',
        'occurred_at',
        'operation',
        'path',
        'allowed',
        'token_display_name',
        'token_policies',
        'token_accessor_hash',
        'remote_address',
        'actor_class',
        'event_sha256',
        'secret_checkout_id',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'allowed' => 'boolean',
        'token_policies' => 'array',
    ];

    public function checkout(): BelongsTo
    {
        return $this->belongsTo(SecretCheckout::class, 'secret_checkout_id');
    }
}
