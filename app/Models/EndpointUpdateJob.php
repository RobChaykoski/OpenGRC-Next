<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

/**
 * An approval-gated, structured endpoint update job.
 *
 * The server stores only update identifiers (Windows Update GUIDs, winget ids,
 * apt/dnf package names, brew formula names or softwareupdate labels), never
 * shell commands. A different administrator must approve a request; the agent
 * claims an approved in-window job and posts a metadata-only result.
 *
 * @property int $id
 * @property string $client_id
 * @property string $asset_identifier
 * @property string|null $hostname
 * @property string $kind
 * @property array<int, string> $identifiers
 * @property string $status
 * @property string $reason
 * @property Carbon|null $maintenance_after
 * @property Carbon|null $maintenance_before
 * @property int|null $requested_by
 * @property Carbon $requested_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $claimed_at
 * @property Carbon|null $finished_at
 * @property array<string, mixed>|null $result
 */
class EndpointUpdateJob extends Model
{
    use LogsActivity;

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STRINGABLE_KINDS = ['windows_update', 'winget', 'apt', 'dnf', 'brew', 'softwareupdate'];

    protected $fillable = [
        'client_id',
        'asset_identifier',
        'hostname',
        'kind',
        'identifiers',
        'status',
        'reason',
        'maintenance_after',
        'maintenance_before',
        'requested_by',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
        'claimed_at',
        'finished_at',
        'result',
    ];

    protected $casts = [
        'identifiers' => 'array',
        'maintenance_after' => 'datetime',
        'maintenance_before' => 'datetime',
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
        'claimed_at' => 'datetime',
        'finished_at' => 'datetime',
        'result' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING_APPROVAL,
            self::STATUS_APPROVED,
            self::STATUS_DISPATCHED,
        ], true);
    }

    public function isWindowOpen(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        if ($this->maintenance_after !== null && $now->lt($this->maintenance_after)) {
            return false;
        }
        if ($this->maintenance_before !== null && $now->gt($this->maintenance_before)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<int, string>  $identifiers
     */
    public static function identifierProblem(string $kind, array $identifiers): ?string
    {
        if (! in_array($kind, self::STRINGABLE_KINDS, true)) {
            return 'Unsupported update job kind.';
        }

        foreach ($identifiers as $identifier) {
            $id = trim($identifier);
            if ($kind === 'windows_update' && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id) !== 1) {
                return 'Windows Update identifiers must be update GUIDs.';
            }
            if ($kind === 'winget' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/', $id) !== 1) {
                return 'winget identifiers must be exact package ids.';
            }
            if ($kind === 'apt' && preg_match('/^[a-z0-9][a-z0-9+.-]{0,127}$/', $id) !== 1) {
                return 'apt identifiers must be exact Debian package names.';
            }
            if ($kind === 'dnf' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/', $id) !== 1) {
                return 'dnf identifiers must be exact package names.';
            }
            if ($kind === 'brew' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+@\/-]{0,127}$/', $id) !== 1) {
                return 'brew identifiers must be exact formula names.';
            }
            if ($kind === 'softwareupdate' && preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._+()-]{0,127}$/', $id) !== 1) {
                return 'softwareupdate identifiers must be exact update labels.';
            }
        }

        return null;
    }
}
