<?php

namespace App\Models;

use App\Enums\DataFlowDirection;
use App\Enums\DataFlowFrequency;
use App\Enums\DataFlowMethod;
use App\Enums\DataFlowProvenance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A movement of a dataset between two governed objects (ADR 0063).
 *
 * A flow is an object, not a decorated line: it records the source, target,
 * volume, encryption, method and provenance. Volume and encryption may be
 * unknown; neither is filled in to make the map look complete.
 */
class DataFlow extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    /**
     * Only these objects may appear as an endpoint. The list is deliberately
     * closed: a polymorphic id must not be able to point at an arbitrary model.
     *
     * @var list<class-string<Model>>
     */
    public const NODE_TYPES = [
        Asset::class,
        Application::class,
        Vendor::class,
        DataAsset::class,
    ];

    protected $fillable = [
        'code',
        'name',
        'data_asset_id',
        'source_type',
        'source_id',
        'target_type',
        'target_id',
        'direction',
        'method',
        'frequency',
        'records_per_month',
        'encrypted',
        'encryption_protocol',
        'purpose',
        'provenance',
        'last_verified_at',
        'owner_id',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'direction' => DataFlowDirection::class,
        'method' => DataFlowMethod::class,
        'frequency' => DataFlowFrequency::class,
        'provenance' => DataFlowProvenance::class,
        'records_per_month' => 'integer',
        'encrypted' => 'boolean',
        'last_verified_at' => 'date',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (DataFlow $flow): void {
            foreach (['source', 'target'] as $side) {
                $type = $flow->getAttribute($side.'_type');
                $id = $flow->getAttribute($side.'_id');

                if (! is_string($type) || ! in_array($type, self::NODE_TYPES, true)) {
                    throw ValidationException::withMessages([
                        $side.'_type' => 'Choose a supported object type.',
                    ]);
                }

                if ($id === null || ! $type::query()->whereKey($id)->exists()) {
                    throw ValidationException::withMessages([
                        $side.'_id' => 'Choose an existing '.self::nodeTypeLabel($type).'.',
                    ]);
                }
            }
        });
    }

    public function dataAsset(): BelongsTo
    {
        return $this->belongsTo(DataAsset::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function sourceLabel(): string
    {
        return self::nodeLabel($this->source);
    }

    public function targetLabel(): string
    {
        return self::nodeLabel($this->target);
    }

    public function sourceNodeType(): string
    {
        return self::nodeTypeKey($this->source_type);
    }

    public function targetNodeType(): string
    {
        return self::nodeTypeKey($this->target_type);
    }

    /**
     * @return array<class-string<Model>, string>
     */
    public static function nodeTypeOptions(): array
    {
        return [
            Asset::class => 'System',
            Application::class => 'Application',
            Vendor::class => 'Vendor',
            DataAsset::class => 'Data asset',
        ];
    }

    public static function nodeTypeLabel(string $type): string
    {
        return self::nodeTypeOptions()[$type] ?? 'Object';
    }

    public static function nodeTypeKey(string $type): string
    {
        return match ($type) {
            Asset::class => 'asset',
            Application::class => 'application',
            Vendor::class => 'vendor',
            DataAsset::class => 'data_asset',
            default => 'unknown',
        };
    }

    private static function nodeLabel(?Model $node): string
    {
        return match (true) {
            $node instanceof Asset => $node->name,
            $node instanceof Application => $node->name,
            $node instanceof Vendor => $node->name,
            $node instanceof DataAsset => $node->name,
            default => 'Unknown',
        };
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'data_asset_id',
                'source_type',
                'source_id',
                'target_type',
                'target_id',
                'direction',
                'method',
                'frequency',
                'records_per_month',
                'encrypted',
                'provenance',
                'is_active',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
