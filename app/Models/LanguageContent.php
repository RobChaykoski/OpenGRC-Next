<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One language layer for one object.
 *
 * The object stays canonical. This row is a view of it for a specific audience
 * and locale, not a second source of truth.
 */
class LanguageContent extends Model
{
    protected $fillable = [
        'describable_type',
        'describable_id',
        'language_layer_id',
        'locale',
        'title',
        'description',
        'content',
        'reviewed_by',
        'reviewed_at',
        'version',
    ];

    protected $casts = [
        'content' => 'array',
        'reviewed_at' => 'datetime',
        'version' => 'integer',
    ];

    public function describable(): MorphTo
    {
        return $this->morphTo();
    }

    public function layer(): BelongsTo
    {
        return $this->belongsTo(LanguageLayer::class, 'language_layer_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function value(string $key, mixed $default = null): mixed
    {
        return data_get($this->content, $key, $default);
    }
}
