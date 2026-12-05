<?php

namespace App\Services\Language;

use App\Enums\PracticeStatus;
use App\Models\Practice;
use Illuminate\Validation\ValidationException;

/**
 * Publish a practice only when its required language layers pass.
 *
 * Publishing is a deliberate act. Drafts can be incomplete; a practice that
 * users are asked to follow cannot.
 */
final class PracticePublisher
{
    public function __construct(private readonly LanguageValidator $validator) {}

    public function publish(Practice $practice): LanguageValidationReport
    {
        $report = $this->validator->validate($practice);

        if (! $report->passed()) {
            throw ValidationException::withMessages([
                'language' => $report->errorMessages() !== []
                    ? $report->errorMessages()
                    : ['The language score must be at least 60 before publishing.'],
            ]);
        }

        $practice->forceFill([
            'status' => PracticeStatus::Active,
            'published_at' => now(),
            'language_score' => $report->score,
        ])->save();

        return $report;
    }

    public function unpublish(Practice $practice): void
    {
        $practice->forceFill([
            'status' => PracticeStatus::Draft,
            'published_at' => null,
        ])->save();
    }
}
