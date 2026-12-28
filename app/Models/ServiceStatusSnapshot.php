<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Latest probe result for one configured service in the command centre.
 *
 * @property int $id
 * @property string $service_key
 * @property string $status
 * @property int|null $http_status
 * @property int|null $latency_ms
 * @property string|null $error_message
 * @property CarbonInterface $checked_at
 */
class ServiceStatusSnapshot extends Model
{
    protected $fillable = [
        'service_key',
        'status',
        'http_status',
        'latency_ms',
        'error_message',
        'checked_at',
    ];

    protected $casts = [
        'http_status' => 'integer',
        'latency_ms' => 'integer',
        'checked_at' => 'datetime',
    ];
}
