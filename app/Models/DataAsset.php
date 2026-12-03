<?php

namespace App\Models;

use App\Enums\DataExposure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A dataset, not a server. One system can hold many datasets, and one dataset
 * can be copied to several systems; the asset and application links describe
 * where it primarily lives, not every copy.
 */
class DataAsset extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'description',
        'owner_id',
        'asset_id',
        'application_id',
        'classification_id',
        'sensitivity',
        'record_count',
        'data_types',
        'exposure',
        'jurisdictions',
        'regulatory_regimes',
        'business_criticality',
        'is_active',
        'last_reviewed_at',
        'created_by',
    ];

    protected $casts = [
        'sensitivity' => 'integer',
        'record_count' => 'integer',
        'data_types' => 'array',
        'exposure' => DataExposure::class,
        'jurisdictions' => 'array',
        'regulatory_regimes' => 'array',
        'business_criticality' => 'integer',
        'is_active' => 'boolean',
        'last_reviewed_at' => 'date',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return BelongsTo<DataClassification, $this>
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(DataClassification::class, 'classification_id');
    }

    /**
     * @return BelongsToMany<Vendor, $this>
     */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'data_asset_vendor')
            ->withPivot(['purpose'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Implementation, $this>
     */
    public function implementations(): BelongsToMany
    {
        return $this->belongsToMany(Implementation::class, 'data_asset_implementation')
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Risk, $this>
     */
    public function risks(): BelongsToMany
    {
        return $this->belongsToMany(Risk::class, 'data_asset_risk')
            ->withTimestamps();
    }

    /**
     * @return HasMany<DataFlow, $this>
     */
    public function flows(): HasMany
    {
        return $this->hasMany(DataFlow::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'owner_id',
                'asset_id',
                'application_id',
                'classification_id',
                'sensitivity',
                'record_count',
                'exposure',
                'business_criticality',
                'is_active',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
