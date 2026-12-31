<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One-time nonce for proof-of-possession credential renewal.
 *
 * @property int $id
 * @property int $endpoint_device_id
 * @property int $endpoint_agent_credential_id
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 */
class EndpointAgentNonce extends Model
{
    protected $fillable = [
        'endpoint_device_id',
        'endpoint_agent_credential_id',
        'nonce_hash',
        'expires_at',
        'used_at',
    ];

    protected $hidden = [
        'nonce_hash',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<EndpointDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(EndpointDevice::class, 'endpoint_device_id');
    }
}
