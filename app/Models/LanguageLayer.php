<?php

namespace App\Models;

use App\Enums\LanguageLayerKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the four audiences an object can speak to.
 *
 * The rows are reference data, seeded by migration: business, operational,
 * technical and compliance.
 */
class LanguageLayer extends Model
{
    protected $fillable = ['key', 'name', 'sort'];

    protected $casts = [
        'key' => LanguageLayerKey::class,
        'sort' => 'integer',
    ];

    public function contents(): HasMany
    {
        return $this->hasMany(LanguageContent::class);
    }

    public static function idFor(LanguageLayerKey|string $key): int
    {
        $key = $key instanceof LanguageLayerKey ? $key->value : $key;

        /** @var array<string, int> $ids */
        static $ids = [];

        return $ids[$key] ??= (int) static::query()->where('key', $key)->value('id');
    }
}
