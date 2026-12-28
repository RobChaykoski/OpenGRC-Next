<?php

namespace App\Support\Evidence;

/**
 * Human labels for the evidence types emitted by connectors.
 *
 * Unknown types fall back to a sentence-case headline instead of exposing a
 * raw slug such as "posture-inventory" in the interface.
 */
final class EvidenceTypeLabel
{
    public static function label(?string $type): string
    {
        $type = trim((string) $type);

        if ($type === '') {
            return __('evidence.types.unknown');
        }

        $key = 'evidence.types.'.str_replace(['-', ' '], '_', $type);
        $label = __($key);

        return is_string($label) && $label !== $key
            ? $label
            : ucfirst(str_replace(['-', '_'], ' ', strtolower($type)));
    }
}
