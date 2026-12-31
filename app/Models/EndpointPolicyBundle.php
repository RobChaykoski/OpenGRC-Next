<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A signed, versioned endpoint policy bundle published to agents.
 *
 * The server stores the exact envelope (base64 payload + signature) produced
 * offline by the policy signing key. It does not store the private signing key.
 *
 * @property int $id
 * @property string $version
 * @property string $payload_sha256
 * @property array<string, mixed> $envelope
 * @property Carbon $published_at
 * @property int|null $created_by
 */
class EndpointPolicyBundle extends Model
{
    protected $fillable = [
        'version',
        'payload_sha256',
        'envelope',
        'published_at',
        'created_by',
    ];

    protected $casts = [
        'envelope' => 'array',
        'published_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
