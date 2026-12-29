<?php

namespace App\Services\Data;

use App\Models\DataClassification;
use Illuminate\Support\Collection;

/**
 * Turn OpenMetadata database metadata into reviewable compliance suggestions.
 *
 * The advisor never talks to a database, never reads rows and never changes a
 * register directly. It only proposes a classification, sensitivity and data
 * types from catalog tags; a person must accept or dismiss the suggestion.
 * Regulatory regimes and business criticality are deliberately left for the
 * reviewer because the catalog cannot establish them.
 */
final class SqlComplianceAdvisor
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  Collection<string, DataClassification>  $classifications
     * @return array{
     *     classification_code: string|null,
     *     classification_label: string|null,
     *     classification_id: int|null,
     *     sensitivity: int|null,
     *     sensitivity_label: string|null,
     *     data_types: list<string>,
     *     data_type_labels: list<string>,
     *     rationale: list<string>,
     *     confidence: string,
     *     coverage: array{classified: int, tables: int, percent: float|null}
     * }
     */
    public function suggest(array $payload, Collection $classifications): array
    {
        $tags = is_array($payload['classificationTags'] ?? null) ? $payload['classificationTags'] : [];
        $mapped = is_array($payload['mappedClassifications'] ?? null) ? $payload['mappedClassifications'] : [];
        $rules = config('openmetadata.suggestion_rules', []);
        $rules = is_array($rules) ? $rules : [];

        $chosenCode = null;
        $chosenClassification = null;
        $chosenRank = -1;
        $chosenSensitivity = null;
        $dataTypes = [];
        $rationale = [];
        $matchedTag = false;

        foreach ($tags as $tag => $count) {
            if (! is_string($tag) || ! is_numeric($count)) {
                continue;
            }

            $rule = is_array($rules[$tag] ?? null) ? $rules[$tag] : null;

            if ($rule === null) {
                continue;
            }

            $matchedTag = true;
            $code = is_string($rule['classification'] ?? null) ? $rule['classification'] : null;
            $classification = $code !== null ? $classifications->get($code) : null;
            $rank = $classification?->levelRank() ?? 0;
            $sensitivity = is_numeric($rule['sensitivity'] ?? null)
                ? max(1, min(5, (int) $rule['sensitivity']))
                : null;

            if ($classification !== null && ($rank > $chosenRank || ($rank === $chosenRank && ($sensitivity ?? 0) > ($chosenSensitivity ?? 0)))) {
                $chosenCode = $code;
                $chosenClassification = $classification;
                $chosenRank = $rank;
            }

            if ($sensitivity !== null) {
                $chosenSensitivity = max($chosenSensitivity ?? 0, $sensitivity);
            }

            foreach ((array) ($rule['data_types'] ?? []) as $type) {
                if (is_string($type) && $type !== '') {
                    $dataTypes[$type] = true;
                }
            }

            $rationale[] = __('sql_compliance.suggestions.tag_rationale', [
                'tag' => $tag,
                'count' => (int) $count,
            ]);
        }

        foreach ($mapped as $code => $count) {
            if (! is_string($code) || ! is_numeric($count)) {
                continue;
            }

            $classification = $classifications->get($code);

            if ($classification === null) {
                continue;
            }

            $rank = $classification->levelRank();
            $sensitivity = max(1, min(5, $rank));

            if ($rank > $chosenRank || ($rank === $chosenRank && $sensitivity > ($chosenSensitivity ?? 0))) {
                $chosenCode = $code;
                $chosenClassification = $classification;
                $chosenRank = $rank;
            }

            $chosenSensitivity = max($chosenSensitivity ?? 0, $sensitivity);

            foreach ($this->dataTypesForCode($code) as $type) {
                $dataTypes[$type] = true;
            }

            if (! $matchedTag) {
                $rationale[] = __('sql_compliance.suggestions.mapped_rationale', [
                    'code' => $code,
                    'count' => (int) $count,
                ]);
            }
        }

        $tables = (int) ($payload['tableCount'] ?? 0);
        $classified = (int) ($payload['classifiedTableCount'] ?? 0);
        $coverage = [
            'classified' => $classified,
            'tables' => $tables,
            'percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
        ];

        if ($chosenClassification === null) {
            $rationale = [__('sql_compliance.suggestions.unclassified')];
        }

        $confidence = match (true) {
            $chosenClassification === null => 'none',
            $tables > 0 && $classified >= $tables => 'high',
            default => 'partial',
        };

        $sensitivityLabel = $chosenSensitivity !== null
            ? __('data_asset.sensitivity.'.$chosenSensitivity)
            : null;

        $dataTypeKeys = array_keys($dataTypes);

        return [
            'classification_code' => $chosenCode,
            'classification_label' => $chosenClassification?->label,
            'classification_id' => $chosenClassification?->getKey(),
            'sensitivity' => $chosenSensitivity,
            'sensitivity_label' => is_string($sensitivityLabel) ? $sensitivityLabel : null,
            'data_types' => $dataTypeKeys,
            'data_type_labels' => array_map(
                fn (string $type): string => __('data_asset.data_types.'.$type),
                $dataTypeKeys,
            ),
            'rationale' => array_values(array_unique($rationale)),
            'confidence' => $confidence,
            'coverage' => $coverage,
        ];
    }

    /**
     * @return list<string>
     */
    private function dataTypesForCode(string $code): array
    {
        return match (true) {
            in_array($code, ['personal_information', 'pii', 'customer_pii'], true) => ['pii'],
            in_array($code, ['phi', 'clinical_records', 'health_research'], true) => ['phi'],
            $code === 'cardholder_data' => ['pci'],
            in_array($code, ['financial_records', 'kyc_records'], true) => ['financial'],
            $code === 'secret_material' => ['credentials'],
            in_array($code, ['source_code', 'intellectual_property'], true) => ['source_code'],
            in_array($code, ['confidential_business', 'commercial'], true) => ['commercial'],
            default => [],
        };
    }
}
