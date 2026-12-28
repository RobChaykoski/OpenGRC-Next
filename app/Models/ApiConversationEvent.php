<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A metadata-only record of one app-to-app API conversation.
 *
 * It stores who called whom, the HTTP method, the sanitised route/path,
 * status, latency and a sanitised error summary. It never stores request or
 * response bodies, query strings, headers, cookies, tokens or passwords.
 *
 * @property int $id
 * @property string $direction
 * @property string $source_app
 * @property string|null $target_app
 * @property string $method
 * @property string $path
 * @property string|null $host
 * @property int|null $status_code
 * @property int|null $latency_ms
 * @property bool $success
 * @property string|null $error_class
 * @property string|null $error_message
 * @property CarbonInterface $occurred_at
 * @property CarbonInterface|null $created_at
 */
class ApiConversationEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'direction',
        'source_app',
        'target_app',
        'method',
        'path',
        'host',
        'status_code',
        'latency_ms',
        'success',
        'error_class',
        'error_message',
        'occurred_at',
        'created_at',
    ];

    protected $casts = [
        'status_code' => 'integer',
        'latency_ms' => 'integer',
        'success' => 'boolean',
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @param  Builder<ApiConversationEvent>  $query
     * @return Builder<ApiConversationEvent>
     */
    public function scopeSince(Builder $query, CarbonInterface $since): Builder
    {
        return $query->where('occurred_at', '>=', $since);
    }

    /**
     * @param  Builder<ApiConversationEvent>  $query
     * @return Builder<ApiConversationEvent>
     */
    public function scopeOutbound(Builder $query): Builder
    {
        return $query->where('direction', 'outbound');
    }

    /**
     * @param  Builder<ApiConversationEvent>  $query
     * @return Builder<ApiConversationEvent>
     */
    public function scopeInbound(Builder $query): Builder
    {
        return $query->where('direction', 'inbound');
    }
}
