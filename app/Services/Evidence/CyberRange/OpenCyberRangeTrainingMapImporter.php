<?php

namespace App\Services\Evidence\CyberRange;

use App\Enums\Applicability;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlStatus;
use App\Enums\ControlType;
use App\Enums\DocumentClassification;
use App\Enums\Effectiveness;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceQualityStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\StandardStatus;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Standard;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Import the OpenCyberRange OpenGRC training-to-control map.
 *
 * OpenCyberRange owns the labs and exports a proposal. OpenGRC owns the
 * control catalogue: existing controls are never modified, and new draft
 * controls are only created when the operator explicitly opts in with
 * --adopt-controls. Only allowlisted metadata crosses the boundary; learner
 * rows, flags, answer keys and submission content are rejected.
 */
final class OpenCyberRangeTrainingMapImporter
{
    public const SCHEMA = 1;

    public const EVIDENCE_TYPE = 'training-control-map';

    public const STANDARD_CODE = 'SMALLBIZ-TOP10';

    public const STANDARD_NAME = 'OpenGRC Small Business Top 10';

    private const MAX_CONTROLS = 100;

    private const MAX_LABS_PER_CONTROL = 50;

    /** @var array<int, string> */
    private const LEVELS = ['beginner', 'intermediate', 'advanced', 'expert'];

    public function __construct(
        protected EvidenceIngestor $ingestor,
    ) {}

    /**
     * @return array{
     *     source: string,
     *     schema: int|null,
     *     controls: int,
     *     labs: int,
     *     created: int,
     *     duplicate: int,
     *     failed: int,
     *     controls_created: int,
     *     controls_linked: int,
     *     controls_missing: int,
     *     hash_verified: bool,
     *     dry_run: bool,
     *     warnings: array<int, string>,
     *     errors: array<int, string>
     * }
     */
    public function import(
        string $json,
        string $sourceName,
        ?string $expectedSha256 = null,
        bool $allowUnhashed = false,
        bool $adoptControls = false,
        bool $dryRun = false,
    ): array {
        $report = [
            'source' => $sourceName,
            'schema' => null,
            'controls' => 0,
            'labs' => 0,
            'created' => 0,
            'duplicate' => 0,
            'failed' => 0,
            'controls_created' => 0,
            'controls_linked' => 0,
            'controls_missing' => 0,
            'hash_verified' => false,
            'dry_run' => $dryRun,
            'warnings' => [],
            'errors' => [],
        ];

        $fileHash = hash('sha256', $json);

        if ($expectedSha256 !== null) {
            if (preg_match('/^[a-f0-9]{64}$/', $expectedSha256) !== 1) {
                $report['failed'] = 1;
                $report['errors'][] = 'The expected SHA-256 must be 64 lowercase hex characters.';

                return $report;
            }

            if (! hash_equals($expectedSha256, $fileHash)) {
                $report['failed'] = 1;
                $report['errors'][] = 'The file SHA-256 does not match the expected value.';

                return $report;
            }

            $report['hash_verified'] = true;
        } elseif (! $allowUnhashed) {
            $report['failed'] = 1;
            $report['errors'][] = 'A file SHA-256 is required. Pass --sha256, or use --allow-unhashed to store the map as low confidence.';

            return $report;
        } else {
            $report['warnings'][] = 'The map is unhashed. It is stored with low confidence; authenticity is not established.';
        }

        if (str_contains($json, 'OCR{')) {
            $report['failed'] = 1;
            $report['errors'][] = 'The map contains an OCR{...} flag pattern and was rejected.';

            return $report;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $report['failed'] = 1;
            $report['errors'][] = 'The training map is not valid JSON.';

            return $report;
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            $report['failed'] = 1;
            $report['errors'][] = 'The training map must be a JSON object.';

            return $report;
        }

        $map = $this->normalise($decoded, $report['errors']);

        if ($map === null) {
            $report['failed'] = 1;

            return $report;
        }

        $report['schema'] = $map['schema'];
        $report['controls'] = count($map['controls']);
        $report['labs'] = $map['catalogue']['labs'];

        if ($dryRun) {
            foreach ($map['controls'] as $control) {
                $existing = Control::query()->where('code', $control['id'])->first();

                if ($existing instanceof Control) {
                    $report['controls_linked']++;
                } elseif ($adoptControls) {
                    $report['controls_created']++;
                    $report['controls_linked']++;
                } else {
                    $report['controls_missing']++;
                }

                $report['duplicate'] += $this->alreadyImported($sourceName, $control['id'], $fileHash) ? 1 : 0;
            }

            $report['warnings'][] = 'Dry run: no source, control, job or evidence record was written.';

            return $report;
        }

        try {
            $source = $this->resolveSource($sourceName);
        } catch (RuntimeException $exception) {
            $report['failed'] = 1;
            $report['errors'][] = $exception->getMessage();

            return $report;
        }

        $standard = $adoptControls ? $this->ensureStandard() : null;

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Running,
            'started_at' => now(),
            'records_seen' => 0,
        ]);

        $collectedAt = CarbonImmutable::now()->utc();

        foreach ($map['controls'] as $control) {
            $controlModel = Control::query()->where('code', $control['id'])->first();

            if (! $controlModel instanceof Control && $standard instanceof Standard) {
                $controlModel = $this->createControl($standard, $control);
                $report['controls_created']++;
            }

            if (! $controlModel instanceof Control && $adoptControls) {
                $report['errors'][] = "Control {$control['id']} could not be created.";
                $report['failed']++;

                continue;
            }

            if ($controlModel instanceof Control) {
                $report['controls_linked']++;
            } else {
                $report['controls_missing']++;
            }

            $externalId = 'opencyberrange:training-map:'.$control['id'];

            if ($this->latestFileHash($source, $externalId) === $fileHash) {
                $report['duplicate']++;

                continue;
            }

            $payload = [
                'source' => 'opencyberrange',
                'schema' => 'ocr.opengrc-training-map/'.self::SCHEMA,
                'map_status' => $map['status'],
                'catalogue_owner' => $map['catalogue_owner'],
                'proposed_by' => $map['proposed_by'],
                'control' => [
                    'id' => $control['id'],
                    'name' => $control['name'],
                    'goal' => $control['goal'],
                ],
                'levels' => $control['levels'],
                'levels_missing' => $control['levels_missing'],
                'lab_count' => $control['lab_count'],
                'catalogue' => $map['catalogue'],
                'coverage' => $map['coverage'],
                'boundary' => $map['boundary'],
                'verification' => [
                    'file_sha256' => $fileHash,
                    'hash_verified' => $report['hash_verified'],
                    'confidence' => $report['hash_verified'] ? 'medium' : 'low',
                ],
                'received_at' => $collectedAt->toIso8601ZuluString(),
            ];

            try {
                $record = $this->ingestor->ingest(
                    $source,
                    $job,
                    new NormalisedEvidence(
                        externalId: $externalId,
                        evidenceType: self::EVIDENCE_TYPE,
                        status: ControlStatus::Unknown,
                        collectedAt: $collectedAt,
                        payload: $payload,
                        controlIdentifier: $controlModel?->code,
                        observedAt: $collectedAt,
                        provenanceStatus: EvidenceProvenanceStatus::Imported,
                        qualityStatus: $report['hash_verified'] ? EvidenceQualityStatus::Valid : EvidenceQualityStatus::Questionable,
                        integrityStatus: $report['hash_verified'] ? EvidenceIntegrityStatus::Verified : EvidenceIntegrityStatus::Unverified,
                        classification: DocumentClassification::Internal,
                    ),
                );
            } catch (Throwable $exception) {
                $report['failed']++;
                $report['errors'][] = $exception->getMessage();

                continue;
            }

            if ($record->wasRecentlyCreated) {
                $report['created']++;
            } else {
                $report['duplicate']++;
            }
        }

        $job->forceFill([
            'records_seen' => count($map['controls']),
            'records_created' => $report['created'],
            'records_duplicate' => $report['duplicate'],
            'records_failed' => $report['failed'],
            'error' => $report['errors'] === [] ? null : implode(PHP_EOL, array_slice($report['errors'], 0, 5)),
        ])->save();

        $job->markCompleted();
        $source->recordCollectionSuccess($report['failed']);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $errors
     * @return array{
     *     schema: int,
     *     status: string,
     *     catalogue_owner: string,
     *     proposed_by: string,
     *     catalogue: array{labs: int},
     *     controls: array<int, array{
     *         id: string,
     *         name: string,
     *         goal: string,
     *         levels: array<string, array<int, array<string, mixed>>>,
     *         levels_missing: array<int, string>,
     *         lab_count: int
     *     }>,
     *     coverage: array<string, int>,
     *     boundary: array{contains_learner_rows: bool, contains_flags: bool, contains_submission_content: bool}
     * }|null
     */
    private function normalise(array $input, array &$errors): ?array
    {
        if (($input['schema'] ?? null) !== self::SCHEMA) {
            $errors[] = 'The schema is not '.self::SCHEMA.'.';

            return null;
        }

        $status = $this->string($input['status'] ?? null, 32);
        $owner = $this->string($input['catalogue_owner'] ?? null, 64);
        $proposedBy = $this->string($input['proposed_by'] ?? null, 64);
        $catalogue = $input['catalogue'] ?? null;
        $boundary = $input['boundary'] ?? null;

        if ($status === null || $owner === null || $proposedBy === null) {
            $errors[] = 'status, catalogue_owner and proposed_by are required.';
        }

        if (! is_array($catalogue) || ! is_int($catalogue['labs'] ?? null) || $catalogue['labs'] < 0) {
            $errors[] = 'catalogue.labs must be a non-negative integer.';
            $catalogue = ['labs' => 0];
        }

        if (! is_array($boundary)
            || ($boundary['contains_learner_rows'] ?? null) !== false
            || ($boundary['contains_flags'] ?? null) !== false
            || ($boundary['contains_submission_content'] ?? null) !== false
        ) {
            $errors[] = 'The boundary must declare contains_learner_rows, contains_flags and contains_submission_content as false.';
        }

        $controlsInput = $input['controls'] ?? null;

        if (! is_array($controlsInput) || ! array_is_list($controlsInput) || $controlsInput === []) {
            $errors[] = 'controls must be a non-empty array.';

            return null;
        }

        if (count($controlsInput) > self::MAX_CONTROLS) {
            $errors[] = 'controls must contain at most '.self::MAX_CONTROLS.' entries.';

            return null;
        }

        $controls = [];
        $seen = [];

        foreach ($controlsInput as $index => $controlInput) {
            $control = $this->normaliseControl($controlInput, $index, $errors);

            if ($control === null) {
                continue;
            }

            if (isset($seen[$control['id']])) {
                $errors[] = "controls[{$index}] duplicates control {$control['id']}.";

                continue;
            }

            $seen[$control['id']] = true;
            $controls[] = $control;
        }

        $coverage = [];

        if (is_array($input['coverage'] ?? null)) {
            foreach (['controls', 'controls_with_all_levels', 'controls_with_gaps', 'unique_labs'] as $key) {
                if (is_int($input['coverage'][$key] ?? null) && $input['coverage'][$key] >= 0) {
                    $coverage[$key] = $input['coverage'][$key];
                }
            }
        }

        if ($errors !== [] || $status === null || $owner === null || $proposedBy === null || $controls === []) {
            return null;
        }

        return [
            'schema' => self::SCHEMA,
            'status' => $status,
            'catalogue_owner' => $owner,
            'proposed_by' => $proposedBy,
            'catalogue' => ['labs' => $catalogue['labs']],
            'controls' => $controls,
            'coverage' => $coverage,
            'boundary' => [
                'contains_learner_rows' => false,
                'contains_flags' => false,
                'contains_submission_content' => false,
            ],
        ];
    }

    /**
     * @param  array<int, string>  $errors
     * @return array{
     *     id: string,
     *     name: string,
     *     goal: string,
     *     levels: array<string, array<int, array<string, mixed>>>,
     *     levels_missing: array<int, string>,
     *     lab_count: int
     * }|null
     */
    private function normaliseControl(mixed $input, int $index, array &$errors): ?array
    {
        if (! is_array($input)) {
            $errors[] = "controls[{$index}] must be an object.";

            return null;
        }

        $id = $this->string($input['id'] ?? null, 64);
        $name = $this->string($input['name'] ?? null, 255);
        $goal = $this->string($input['goal'] ?? null, 1024);

        if ($id === null || preg_match('/^[A-Z0-9][A-Z0-9._-]{1,63}$/', $id) !== 1) {
            $errors[] = "controls[{$index}].id must be a stable uppercase identifier.";
        }

        if ($name === null || $goal === null) {
            $errors[] = "controls[{$index}] needs name and goal.";
        }

        $levelsInput = $input['levels'] ?? null;

        if (! is_array($levelsInput)) {
            $errors[] = "controls[{$index}].levels must be an object.";

            return null;
        }

        $levels = [];
        $allLabs = 0;

        foreach (self::LEVELS as $level) {
            $labsInput = $levelsInput[$level] ?? [];

            if (! is_array($labsInput) || ! array_is_list($labsInput)) {
                $errors[] = "controls[{$index}].levels.{$level} must be an array.";
                $levels[$level] = [];

                continue;
            }

            $labs = [];

            foreach (array_slice($labsInput, 0, self::MAX_LABS_PER_CONTROL) as $labIndex => $labInput) {
                $lab = $this->normaliseLab($labInput, $index, $level, $labIndex, $errors);

                if ($lab !== null) {
                    $labs[] = $lab;
                }
            }

            if (count($labsInput) > self::MAX_LABS_PER_CONTROL) {
                $errors[] = "controls[{$index}].levels.{$level} has too many labs.";
            }

            $allLabs += count($labs);
            $levels[$level] = $labs;
        }

        $missingInput = $input['levels_missing'] ?? [];
        $missing = [];

        if (is_array($missingInput)) {
            foreach ($missingInput as $level) {
                if (is_string($level) && in_array($level, self::LEVELS, true) && ! in_array($level, $missing, true)) {
                    $missing[] = $level;
                }
            }
        }

        if ($id === null || $name === null || $goal === null) {
            return null;
        }

        return [
            'id' => $id,
            'name' => $name,
            'goal' => $goal,
            'levels' => $levels,
            'levels_missing' => $missing,
            'lab_count' => $allLabs,
        ];
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<string, mixed>|null
     */
    private function normaliseLab(mixed $input, int $controlIndex, string $level, int $labIndex, array &$errors): ?array
    {
        if (! is_array($input)) {
            $errors[] = "controls[{$controlIndex}].levels.{$level}[{$labIndex}] must be an object.";

            return null;
        }

        $slug = $this->string($input['slug'] ?? null, 128);
        $title = $this->string($input['title'] ?? null, 255);

        if ($slug === null || $title === null) {
            $errors[] = "controls[{$controlIndex}].levels.{$level}[{$labIndex}] needs slug and title.";

            return null;
        }

        $competencies = [];

        if (is_array($input['competency_ids'] ?? null)) {
            foreach (array_slice($input['competency_ids'], 0, 20) as $competency) {
                if (! is_array($competency)) {
                    continue;
                }

                $competencyId = $this->string($competency['id'] ?? null, 64);
                $weight = $competency['weight'] ?? null;

                if ($competencyId !== null && (is_int($weight) || is_float($weight))) {
                    $competencies[] = ['id' => $competencyId, 'weight' => $weight];
                }
            }
        }

        $evidenceTypes = [];

        if (is_array($input['evidence_types'] ?? null)) {
            foreach (array_slice($input['evidence_types'], 0, 20) as $type) {
                $value = $this->string($type, 64);

                if ($value !== null) {
                    $evidenceTypes[] = $value;
                }
            }
        }

        return [
            'slug' => $slug,
            'title' => $title,
            'track' => $this->string($input['track'] ?? null, 128) ?? 'Unknown',
            'track_slug' => $this->string($input['track_slug'] ?? null, 128) ?? 'unknown',
            'difficulty' => $this->string($input['difficulty'] ?? null, 32) ?? 'unknown',
            'minutes' => is_int($input['minutes'] ?? null) ? max(0, $input['minutes']) : null,
            'competency_ids' => $competencies,
            'evidence_types' => $evidenceTypes,
            'deep_link' => $this->string($input['deep_link'] ?? null, 255),
        ];
    }

    private function resolveSource(string $sourceName): EvidenceSource
    {
        $source = EvidenceSource::query()->where('name', $sourceName)->first();

        if ($source instanceof EvidenceSource) {
            if ($source->type !== EvidenceSourceType::OpenCyberRange) {
                throw new RuntimeException("The source {$sourceName} is not an OpenCyberRange source.");
            }

            return $source;
        }

        return EvidenceSource::create([
            'name' => $sourceName,
            'type' => EvidenceSourceType::OpenCyberRange,
            'enabled' => false,
            'owner_id' => null,
        ]);
    }

    private function ensureStandard(): Standard
    {
        $standard = Standard::query()->where('code', self::STANDARD_CODE)->first();

        if ($standard instanceof Standard) {
            return $standard;
        }

        $standard = new Standard;
        $standard->forceFill([
            'name' => self::STANDARD_NAME,
            'description' => '<p>Proposed Small Business Top 10 training-to-control catalogue exported by OpenCyberRange. Adopted as a draft for OpenGRC review.</p>',
            'code' => self::STANDARD_CODE,
            'authority' => 'OpenGRC',
            'reference_url' => null,
            'status' => StandardStatus::DRAFT,
        ]);
        $standard->save();

        return $standard;
    }

    /**
     * @param  array{id: string, name: string, goal: string}  $control
     */
    private function createControl(Standard $standard, array $control): Control
    {
        $model = new Control;
        $model->forceFill([
            'standard_id' => $standard->getKey(),
            'code' => $control['id'],
            'title' => $control['name'],
            'description' => $control['goal'],
            'type' => ControlType::OTHER,
            'category' => ControlCategory::OTHER,
            'enforcement' => ControlEnforcementCategory::OTHER,
            'effectiveness' => Effectiveness::UNKNOWN,
            'applicability' => Applicability::UNKNOWN,
        ]);
        $model->save();

        return $model;
    }

    private function latestFileHash(EvidenceSource $source, string $externalId): ?string
    {
        $record = EvidenceRecord::query()
            ->where('source_id', $source->getKey())
            ->where('external_id', $externalId)
            ->latest('id')
            ->first();

        if (! $record instanceof EvidenceRecord) {
            return null;
        }

        $value = data_get($record->payload, 'verification.file_sha256');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function alreadyImported(string $sourceName, string $controlId, string $fileHash): bool
    {
        $source = EvidenceSource::query()->where('name', $sourceName)->first();

        if (! $source instanceof EvidenceSource) {
            return false;
        }

        return $this->latestFileHash($source, 'opencyberrange:training-map:'.$controlId) === $fileHash;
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
