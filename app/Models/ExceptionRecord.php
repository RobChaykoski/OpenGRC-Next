<?php

namespace App\Models;

use App\Enums\ExceptionStatus;
use Database\Factories\ExceptionRecordFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A formal, time-bound decision to accept a deviation from a requirement.
 *
 * The record is always scoped to the requirement it waives: a policy, control,
 * vendor, asset or risk. A generic, unattached exception is not allowed
 * (ADR 0024, ADR 0061). `policy_id` is retained for reporting compatibility and
 * mirrors the subject for policy-scoped rows.
 */
class ExceptionRecord extends Model
{
    /** @use HasFactory<ExceptionRecordFactory> */
    use HasFactory, SoftDeletes;

    use LogsActivity;

    /**
     * The subjects an exception can waive. Keep this list closed: a new subject
     * is a reviewed change with its own relation manager and tests.
     *
     * @var array<int, class-string<Model>>
     */
    public const SUBJECT_TYPES = [
        Policy::class,
        Control::class,
        Vendor::class,
        Asset::class,
        Risk::class,
    ];

    protected $table = 'exceptions';

    protected $fillable = [
        'subject_type',
        'subject_id',
        'policy_id',
        'name',
        'description',
        'justification',
        'risk_assessment',
        'compensating_controls',
        'status',
        'requested_date',
        'effective_date',
        'expiration_date',
        'requested_by',
        'approved_by',
        'created_by',
        'updated_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => ExceptionStatus::class,
        'requested_date' => 'date',
        'effective_date' => 'date',
        'expiration_date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Boot the model.
     */
    protected static function booted(): void
    {
        static::saving(function (ExceptionRecord $exception): void {
            $exception->normaliseSubject();
        });

        static::creating(function (ExceptionRecord $exception): void {
            if (auth()->check() && $exception->created_by === null) {
                $exception->created_by = auth()->id();
            }
        });

        static::updating(function (ExceptionRecord $exception): void {
            if (auth()->check()) {
                $exception->updated_by = auth()->id();
            }
        });
    }

    /**
     * Keep the subject and the legacy policy_id column in step, and refuse an
     * exception that is not attached to a supported requirement.
     */
    protected function normaliseSubject(): void
    {
        // Legacy callers create policy exceptions with `policy_id` only.
        if ($this->subject_type === null && $this->policy_id !== null) {
            $this->subject_type = Policy::class;
            $this->subject_id = $this->policy_id;
        }

        if ($this->subject_type === null || $this->subject_id === null) {
            throw new InvalidArgumentException('An exception must be scoped to a policy, control, vendor, asset or risk.');
        }

        if (! in_array($this->subject_type, self::SUBJECT_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported exception subject [{$this->subject_type}].");
        }

        if ($this->subject_type === Policy::class) {
            $this->attributes['policy_id'] = $this->subject_id;
        } else {
            $this->attributes['policy_id'] = null;
        }
    }

    /**
     * The requirement this exception waives.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the user who requested this exception.
     *
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Get the user who approved this exception.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Get the user who created this exception.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who last updated this exception.
     *
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * A stable name for the requirement, even if the subject was deleted.
     */
    public function subjectLabel(): string
    {
        $subject = $this->subject;

        if ($subject === null) {
            return sprintf('%s #%s', class_basename((string) $this->subject_type), $this->subject_id);
        }

        if ($subject instanceof Control) {
            $label = trim(($subject->code ?? '').' '.($subject->title ?? ''));

            return $label !== '' ? $label : 'Control #'.$subject->getKey();
        }

        return (string) ($subject->name ?? class_basename($subject));
    }

    /**
     * A human label for the type of requirement.
     */
    public function subjectTypeLabel(): string
    {
        return match ($this->subject_type) {
            Policy::class => 'Policy',
            Control::class => 'Control',
            Vendor::class => 'Vendor',
            Asset::class => 'Asset',
            Risk::class => 'Risk',
            default => class_basename((string) $this->subject_type),
        };
    }

    /**
     * Check if the exception is currently active.
     */
    public function isActive(): bool
    {
        if ($this->status !== ExceptionStatus::Approved) {
            return false;
        }

        $now = now()->startOfDay();

        if ($this->effective_date && $this->effective_date->greaterThan($now)) {
            return false;
        }

        if ($this->expiration_date && $this->expiration_date->lessThan($now)) {
            return false;
        }

        return true;
    }

    /**
     * Check if the exception has expired.
     */
    public function isExpired(): bool
    {
        if (! $this->expiration_date) {
            return false;
        }

        return $this->expiration_date->lessThan(now()->startOfDay());
    }

    /**
     * Scope a query to only include active exceptions.
     *
     * @param  Builder<ExceptionRecord>  $query
     * @return Builder<ExceptionRecord>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', ExceptionStatus::Approved)
            ->where(function (Builder $q): void {
                $q->whereNull('effective_date')
                    ->orWhere('effective_date', '<=', now());
            })
            ->where(function (Builder $q): void {
                $q->whereNull('expiration_date')
                    ->orWhere('expiration_date', '>=', now());
            });
    }

    /**
     * Scope a query to only include pending exceptions.
     *
     * @param  Builder<ExceptionRecord>  $query
     * @return Builder<ExceptionRecord>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', ExceptionStatus::Pending);
    }

    /**
     * Scope a query to only include expired exceptions.
     *
     * @param  Builder<ExceptionRecord>  $query
     * @return Builder<ExceptionRecord>
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('status', ExceptionStatus::Approved)
            ->whereNotNull('expiration_date')
            ->where('expiration_date', '<', now());
    }

    /**
     * Scope a query to exceptions that waive a given subject type.
     *
     * @param  Builder<ExceptionRecord>  $query
     * @return Builder<ExceptionRecord>
     */
    public function scopeForSubjectType(Builder $query, string $subjectType): Builder
    {
        return $query->where('subject_type', $subjectType);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'expiration_date', 'approved_by'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
