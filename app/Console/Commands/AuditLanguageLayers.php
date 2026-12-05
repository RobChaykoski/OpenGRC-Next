<?php

namespace App\Console\Commands;

use App\Models\Practice;
use App\Services\Language\LanguageValidator;
use App\Services\Language\PracticePublisher;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Audit the language layers of every practice.
 *
 * Published practices must pass. Drafts may fail; that is what drafting is for.
 * With --publish, passing drafts go through the same gate.
 */
class AuditLanguageLayers extends Command
{
    protected $signature = 'opengrc:language:audit
                            {--publish : Publish drafts that pass the gate}';

    protected $description = 'Validate the language layers on practices, and optionally publish passing drafts';

    public function handle(LanguageValidator $validator, PracticePublisher $publisher): int
    {
        $practices = Practice::query()->orderBy('code')->get();

        if ($practices->isEmpty()) {
            $this->warn('No practices found. Run the PracticeSeeder first.');

            return self::SUCCESS;
        }

        $rows = [];
        $failures = 0;

        foreach ($practices as $practice) {
            $report = $validator->validate($practice);
            $published = $practice->isPublished();
            $status = $practice->status->getLabel();

            if ($published && ! $report->passed()) {
                $failures++;
            }

            if ($this->option('publish') && ! $published && $report->passed()) {
                try {
                    $publisher->publish($practice);
                    $status = 'Published';
                } catch (ValidationException) {
                    $status = 'Blocked';
                    $failures++;
                }
            }

            $rows[] = [
                $practice->code,
                $practice->name,
                $status,
                $report->score,
                $report->band,
                $report->grade,
                count($report->errors),
                count($report->warnings),
            ];

            if ($report->errors !== []) {
                foreach ($report->errors as $error) {
                    $this->line("  <fg=red>{$practice->code}</> {$error}");
                }
            }
        }

        $this->table(
            ['Code', 'Practice', 'Status', 'Score', 'Band', 'Grade', 'Errors', 'Warnings'],
            $rows,
        );

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
