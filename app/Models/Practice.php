<?php

namespace App\Models;

use App\Enums\EffortLevel;
use App\Enums\ImpactLevel;
use App\Enums\PracticeStatus;
use App\Models\Concerns\HasLanguageLayers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

/**
 * The operational truth of OpenGRC.
 *
 * A practice is the work someone actually does. Controls, frameworks, metrics
 * and evidence are views or support around it, not the primary object.
 */
class Practice extends Model
{
    use HasFactory;
    use HasLanguageLayers;
    use SoftDeletes;

    protected $fillable = [
        'code',
        'slug',
        'name',
        'category',
        'status',
        'effort',
        'impact',
        'owner_id',
        'language_score',
        'published_at',
    ];

    protected $casts = [
        'status' => PracticeStatus::class,
        'effort' => EffortLevel::class,
        'impact' => ImpactLevel::class,
        'language_score' => 'integer',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Practice $practice): void {
            if ($practice->controls()->exists()) {
                throw new LogicException('A practice mapped to controls cannot be deleted.');
            }

            if ($practice->evidenceRecords()->exists()) {
                throw new LogicException('A practice with evidence cannot be deleted.');
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function controls(): BelongsToMany
    {
        return $this->belongsToMany(Control::class, 'practice_control')
            ->withPivot(['mapping_type', 'note'])
            ->withTimestamps();
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(PracticeMetric::class);
    }

    public function evidenceRecords(): BelongsToMany
    {
        return $this->belongsToMany(EvidenceRecord::class, 'evidence_practice')
            ->withTimestamps();
    }

    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'practice_dependencies',
            'practice_id',
            'depends_on_practice_id',
        )->withTimestamps();
    }

    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'practice_dependencies',
            'depends_on_practice_id',
            'practice_id',
        )->withTimestamps();
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null && $this->status === PracticeStatus::Active;
    }

    public function isDeletable(): bool
    {
        return ! $this->controls()->exists() && ! $this->evidenceRecords()->exists();
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('status', PracticeStatus::Active->value);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', PracticeStatus::Active->value);
    }
}
