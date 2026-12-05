<?php

namespace App\Models\Concerns;

use App\Enums\LanguageLayerKey;
use App\Models\LanguageContent;
use App\Models\LanguageLayer;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Give a model the four language layers without duplicating columns.
 */
trait HasLanguageLayers
{
    public function languageContents(): MorphMany
    {
        return $this->morphMany(LanguageContent::class, 'describable');
    }

    public function languageContent(LanguageLayerKey|string $layer, ?string $locale = null): ?LanguageContent
    {
        $key = $layer instanceof LanguageLayerKey ? $layer : LanguageLayerKey::from($layer);
        $locale ??= app()->getLocale();
        $fallback = (string) config('app.fallback_locale', 'en');

        $contents = $this->languageContents()
            ->where('language_layer_id', LanguageLayer::idFor($key));

        $content = (clone $contents)->where('locale', $locale)->first();

        if ($content !== null || $locale === $fallback) {
            return $content;
        }

        return (clone $contents)->where('locale', $fallback)->first();
    }

    public function hasLanguageContent(LanguageLayerKey|string $layer, ?string $locale = null): bool
    {
        return $this->languageContent($layer, $locale) !== null;
    }
}
