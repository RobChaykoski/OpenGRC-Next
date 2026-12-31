<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Single-use, short-lived enrollment token bound to a client and asset.
 *
 * @property int $id
 * @property string $client_id
 * @property string $asset_identifier
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 */
class EndpointEnrollmentToken extends Model
{
    protected $fillable = [
        'client_id',
        'asset_identifier',
        'token_hash',
        'expires_at',
        'used_at',
        'created_by',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
