<?php

namespace App\Services\Language;

use App\Enums\LanguageLayerKey;
use App\Models\LanguageContent;
use App\Models\Practice;

/**
 * The publishing gate for the four language layers.
 *
 * It validates what a reader sees, not whether the underlying control exists.
 * Framework identifiers are allowed in the compliance layer and banned from the
 * business and operational titles. Missing layers are errors; thin writing is a
 * warning unless it crosses the readability or jargon line.
 */
final class LanguageValidator
{
    public function validate(Practice $practice): LanguageValidationReport
    {
        $errors = [];
        $warnings = [];
        $score = 0;

        /** @var array<string, LanguageContent|null> $layers */
        $layers = [];

        foreach ((array) config('language_layers.entity_requirements.'.Practice::class, []) as $key) {
            $layer = LanguageLayerKey::from((string) $key);
            $content = $practice->languageContent($layer);
            $layers[$layer->value] = $content;

            if ($content === null) {
                $errors[$layer->value] = 'Add the '.$layer->getLabel().' language before publishing.';

                continue;
            }

            if (trim($content->title) === '') {
                $errors[$layer->value.'.title'] = 'The '.$layer->getLabel().' layer needs a title.';
            }

            foreach ((array) config('language_layers.required_content.'.$layer->value, []) as $field) {
                if (is_array($field)) {
                    if (! $this->hasAny($content, $field)) {
                        $errors[$layer->value.'.'.$field[0]] = 'The '.$layer->getLabel().' layer needs one of: '.implode(', ', $field).'.';
                    }

                    continue;
                }

                if (! $this->hasValue($content, (string) $field)) {
                    $errors[$layer->value.'.'.$field] = 'The '.$layer->getLabel().' layer needs '.$this->humanise((string) $field).'.';
                }
            }
        }

        $business = $layers[LanguageLayerKey::Business->value] ?? null;
        $operational = $layers[LanguageLayerKey::Operational->value] ?? null;
        $technical = $layers[LanguageLayerKey::Technical->value] ?? null;
        $compliance = $layers[LanguageLayerKey::Compliance->value] ?? null;

        if ($business instanceof LanguageContent) {
            $businessTitle = trim($business->title);

            if ($businessTitle !== '') {
                if (($reference = $this->frameworkReference($businessTitle)) !== null) {
                    $errors['business.title'] = 'Use a business outcome, not a framework reference ('.$reference.').';
                } elseif (($term = $this->jargon($businessTitle)) !== null) {
                    $errors['business.title'] = 'Replace "'.$term.'" with plain language.';
                } else {
                    $score += 10;
                }
            }

            if (trim((string) $business->description) !== '') {
                $score += 10;

                if (mb_strlen(trim((string) $business->description)) < 40) {
                    $warnings['business.description'] = 'A short summary is harder to act on; aim for one full sentence.';
                }
            }

            if ($this->hasValue($business, 'risk')) {
                $score += 10;

                if (($term = $this->jargon((string) $business->value('risk'))) !== null) {
                    $warnings['business.risk'] = 'Consider replacing "'.$term.'" with plain language.';
                }
            }

            if ($this->hasValue($business, 'impact')) {
                $score += 5;
            }
        }

        if ($operational instanceof LanguageContent) {
            $actions = $this->listValue($operational, 'actions');
            $proofs = $this->listValue($operational, 'proof_examples');

            if ($actions !== []) {
                $score += 15;
                $withoutVerb = array_values(array_filter($actions, fn (string $action): bool => ! $this->startsWithVerb($action)));

                if ($withoutVerb !== []) {
                    $warnings['operational.actions'] = 'Start each action with a verb: '.implode(', ', array_slice($withoutVerb, 0, 3)).'.';
                }
            }

            if ($proofs !== []) {
                $score += 15;
                $generic = array_values(array_filter($proofs, fn (string $proof): bool => ! $this->concreteProof($proof)));

                if ($generic !== []) {
                    $warnings['operational.proof_examples'] = 'Name a concrete proof, not just "evidence": '.implode(', ', array_slice($generic, 0, 3)).'.';
                }
            }

            if ($this->hasValue($operational, 'estimated_effort') && $this->hasValue($operational, 'estimated_time')) {
                $score += 5;
            }

            $title = trim($operational->title);
            if ($title !== '' && ($reference = $this->frameworkReference($title)) !== null) {
                $errors['operational.title'] = 'Use an action, not a framework reference ('.$reference.').';
            }
        }

        if ($technical instanceof LanguageContent && $this->hasAny($technical, ['technologies', 'configuration_requirements'])) {
            $score += 10;
        }

        if ($compliance instanceof LanguageContent && $this->hasAny($compliance, ['controls', 'mappings'])) {
            $score += 10;
        }

        $grade = $this->readingGrade($this->readableText($business, $operational));

        if ($grade > 12) {
            $errors['readability'] = 'The reading level is grade '.$grade.'; rewrite for grade 12 or lower.';
        } elseif ($grade > 10) {
            $warnings['readability'] = 'The reading level is grade '.$grade.'; grade 10 or lower is easier to act on.';
        }

        $score += match (true) {
            $grade <= 10 => 5,
            $grade <= 12 => 2,
            default => 0,
        };

        if ($practice->controls()->exists()) {
            $score += 5;
        } else {
            $warnings['compliance.mapping'] = 'No control mapping yet; framework readiness will be incomplete.';
        }

        $score = min(100, $score);
        $band = match (true) {
            $score >= 95 => 'Gold',
            $score >= 80 => 'Silver',
            $score >= 60 => 'Bronze',
            default => 'Fail',
        };

        return new LanguageValidationReport(
            score: $score,
            grade: $grade,
            band: $band,
            errors: $errors,
            warnings: $warnings,
        );
    }

    private function hasValue(LanguageContent $content, string $key): bool
    {
        $value = $content->value($key);

        if (is_array($value)) {
            return array_filter($value, fn (mixed $item): bool => filled($item)) !== [];
        }

        return filled($value);
    }

    /**
     * @param  list<string>  $keys
     */
    private function hasAny(LanguageContent $content, array $keys): bool
    {
        foreach ($keys as $key) {
            if ($this->hasValue($content, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function listValue(LanguageContent $content, string $key): array
    {
        $value = $content->value($key, []);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn (mixed $item): string => trim((string) $item), $value),
            fn (string $item): bool => $item !== '',
        ));
    }

    private function readableText(?LanguageContent $business, ?LanguageContent $operational): string
    {
        $parts = [];

        if ($business instanceof LanguageContent) {
            $parts[] = $business->title;
            $parts[] = (string) $business->description;
            $parts[] = (string) $business->value('risk');
            $parts[] = (string) $business->value('impact');
        }

        if ($operational instanceof LanguageContent) {
            $parts[] = $operational->title;
            $parts = array_merge($parts, $this->listValue($operational, 'actions'));
        }

        return trim(implode(' ', array_filter($parts, fn (string $part): bool => trim($part) !== '')));
    }

    private function readingGrade(string $text): float
    {
        $text = trim(strip_tags($text));

        if ($text === '') {
            return 0.0;
        }

        $sentences = max(1, preg_match_all('/[.!?]+/', $text));
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);

        if ($wordCount === 0) {
            return 0.0;
        }

        $syllables = array_sum(array_map(fn (string $word): int => $this->syllables($word), $words));
        $grade = 0.39 * ($wordCount / $sentences) + 11.8 * ($syllables / $wordCount) - 15.59;

        return round(max(0, $grade), 1);
    }

    private function syllables(string $word): int
    {
        $word = strtolower((string) preg_replace('/[^a-z]/', '', $word));

        if ($word === '') {
            return 0;
        }

        $groups = (int) preg_match_all('/[aeiouy]+/', $word);

        if (preg_match('/[^aeiouy]e$/', $word)) {
            $groups--;
        }

        return max(1, $groups);
    }

    private function frameworkReference(string $text): ?string
    {
        $patterns = [
            '/\bISO\s?\d{4,5}(?::\d{4})?\b/i',
            '/\bSOC\s?2\b/i',
            '/\bNIST\s?[A-Z]{2,}(?:[.-][A-Z0-9]+)*\b/i',
            '/\bCIS\s?(?:Control|Controls)?\s?\d+(?:\.\d+)*\b/i',
            '/\bCMMC\b/i',
            '/\bHIPAA\b/i',
            '/\bGDPR\b/i',
            '/\bPCI\s?DSS\b/i',
            '/\b(?:A|CC|AC|CM|IA|RA|SA|SC|SI|CP|IR|AU|CA|PE|PS|PL|AT|MA|MP|PT|SE|SR|PM|PW|RV|ID|PR|DE|RS|RC|GV)\.[A-Z0-9]{1,5}(?:-\d+)?\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches) === 1) {
                return $matches[0];
            }
        }

        return null;
    }

    private function jargon(string $text): ?string
    {
        foreach ((array) config('language_layers.banned_terms', []) as $term => $replacement) {
            if (stripos($text, (string) $term) !== false) {
                return (string) $term;
            }
        }

        return null;
    }

    private function startsWithVerb(string $action): bool
    {
        $first = strtolower((string) strtok(trim($action), ' '));

        return in_array($first, (array) config('language_layers.action_verbs', []), true);
    }

    private function concreteProof(string $proof): bool
    {
        $proof = trim($proof);

        return mb_strlen($proof) >= 8
            && preg_match('/^(evidence|proof|screenshot|document|report)$/i', $proof) !== 1;
    }

    private function humanise(string $key): string
    {
        return str_replace('_', ' ', $key);
    }
}
