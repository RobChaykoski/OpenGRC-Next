<?php

namespace App\Services\Training;

use App\Models\Control;
use App\Models\EvidenceRecord;
use App\Services\Evidence\CyberRange\OpenCyberRangeTrainingMapImporter;
use Carbon\CarbonInterface;

/**
 * Read-only projection of the latest imported OpenCyberRange training map.
 *
 * Evidence payloads are untrusted input at render time: only allowlisted
 * fields are projected, titles are escaped by Blade, and external links are
 * built from the configured OpenCyberRange base URL plus a strict path shape.
 */
final class TrainingMap
{
    public const EVIDENCE_TYPE = OpenCyberRangeTrainingMapImporter::EVIDENCE_TYPE;

    public const SCHEMA = 'ocr.opengrc-training-map/1';

    /** @var array<int, string> */
    public const LEVELS = ['beginner', 'intermediate', 'advanced', 'expert'];

    /**
     * @return array<string, mixed>|null
     */
    public function forControl(Control $control): ?array
    {
        $record = EvidenceRecord::query()
            ->where('control_id', $control->getKey())
            ->where('evidence_type', self::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        return $record instanceof EvidenceRecord ? $this->fromEvidence($record) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fromEvidence(EvidenceRecord $record): ?array
    {
        if ($record->evidence_type !== self::EVIDENCE_TYPE) {
            return null;
        }

        $payload = $record->payload;

        if (! is_array($payload) || ($payload['schema'] ?? null) !== self::SCHEMA) {
            return null;
        }

        $control = is_array($payload['control'] ?? null) ? $payload['control'] : [];
        $controlId = $this->string($control['id'] ?? null, 64);

        if ($controlId === null) {
            return null;
        }

        $levels = [];
        $labCount = 0;

        foreach (self::LEVELS as $level) {
            $labsInput = data_get($payload, 'levels.'.$level, []);
            $labs = [];

            if (is_array($labsInput)) {
                foreach ($labsInput as $lab) {
                    if (! is_array($lab)) {
                        continue;
                    }

                    $slug = $this->string($lab['slug'] ?? null, 128);
                    $title = $this->string($lab['title'] ?? null, 255);

                    if ($slug === null || $title === null) {
                        continue;
                    }

                    $labs[] = [
                        'slug' => $slug,
                        'title' => $title,
                        'track' => $this->string($lab['track'] ?? null, 128) ?? '',
                        'minutes' => is_int($lab['minutes'] ?? null) ? max(0, $lab['minutes']) : null,
                        'url' => $this->exerciseUrl($this->string($lab['deep_link'] ?? null, 255)),
                    ];
                    $labCount++;
                }
            }

            $levels[$level] = $labs;
        }

        $missing = [];

        foreach ((array) ($payload['levels_missing'] ?? []) as $level) {
            if (is_string($level) && in_array($level, self::LEVELS, true) && ! in_array($level, $missing, true)) {
                $missing[] = $level;
            }
        }

        $verification = is_array($payload['verification'] ?? null) ? $payload['verification'] : [];

        return [
            'evidence_id' => (int) $record->getKey(),
            'evidence_url' => route('filament.app.resources.evidence-records.view', [
                'record' => $record->getKey(),
            ]),
            'collected_at' => $record->collected_at instanceof CarbonInterface ? $record->collected_at : null,
            'control' => [
                'id' => $controlId,
                'name' => $this->string($control['name'] ?? null, 255) ?? $controlId,
                'goal' => $this->string($control['goal'] ?? null, 1024) ?? '',
            ],
            'levels' => $levels,
            'levels_missing' => $missing,
            'lab_count' => $labCount,
            'map_status' => $this->string($payload['map_status'] ?? null, 32) ?? 'proposal',
            'proposed_by' => $this->string($payload['proposed_by'] ?? null, 64) ?? 'OpenCyberRange',
            'catalogue_owner' => $this->string($payload['catalogue_owner'] ?? null, 64) ?? 'OpenGRC',
            'hash_verified' => (bool) ($verification['hash_verified'] ?? false),
            'confidence' => $this->string($verification['confidence'] ?? null, 16) ?? 'low',
        ];
    }

    public function exerciseUrl(?string $path): ?string
    {
        if ($path === null || preg_match('#^/exercises/[a-z0-9-]+$#', $path) !== 1) {
            return null;
        }

        $base = rtrim((string) config('opencyberrange.url', ''), '/');

        if ($base === '' || filter_var($base, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        if (! in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $base.$path;
    }

    private function string(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $maxLength);
    }
}
