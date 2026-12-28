<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit metadata for command centre operations.
 *
 * It records who attempted which action, whether the policy allowed it and the
 * outcome. Secrets, request bodies and raw external identifiers are excluded.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $action
 * @property string|null $service_key
 * @property string $outcome
 * @property string|null $detail
 * @property CarbonInterface|null $created_at
 */
class CommandCentreAction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'action',
        'service_key',
        'outcome',
        'detail',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
