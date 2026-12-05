<?php

namespace App\Services\Language;

/**
 * The result of checking one object's language layers before publication.
 */
final readonly class LanguageValidationReport
{
    /**
     * @param  array<string, string>  $errors
     * @param  array<string, string>  $warnings
     */
    public function __construct(
        public int $score,
        public float $grade,
        public string $band,
        public array $errors = [],
        public array $warnings = [],
    ) {}

    public function passed(): bool
    {
        return $this->errors === [] && $this->score >= 60;
    }

    /**
     * @return list<string>
     */
    public function errorMessages(): array
    {
        return array_values($this->errors);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'score' => $this->score,
            'grade' => $this->grade,
            'band' => $this->band,
            'passed' => $this->passed(),
            'errors' => $this->errors,
            'warnings' => $this->warnings,
        ];
    }
}
