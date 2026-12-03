<?php

namespace App\Services\Data;

use App\Models\DataAsset;
use App\Models\DataFlow;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Composes the governance graph around one data asset (ADR 0063).
 *
 * The typed tables are the authority; this service is a read model. It returns
 * bounded nodes and edges with a relation and provenance, never a row payload.
 */
final class DataMapProjector
{
    public const RELATION_LIMIT = 25;

    /**
     * @return array{
     *     demo: bool,
     *     center: string|null,
     *     nodes: list<array{id: string, label: string, type: string, risk?: array{index: int|null, band: string}, meta?: array<string, string>}>,
     *     edges: list<array{id: string, source: string, target: string, relation: string, provenance: string, label: string}>,
     *     truncated: bool
     * }
     */
    public function forDataAsset(DataAsset $asset): array
    {
        $asset->loadMissing([
            'owner',
            'asset',
            'application',
            'classification',
            'vendors',
            'implementations.controls.standard',
            'risks',
            'risks.owner',
            'flows' => fn ($query) => $query->active()->with(['source', 'target']),
        ]);

        $risk = app(DataAssetRisk::class)->evaluate($asset);
        $center = 'data_asset:'.$asset->getKey();

        $nodes = [];
        $edges = [];
        $truncated = false;

        $this->addNode($nodes, $center, $asset->name, 'data_asset', [
            'Code' => $asset->code,
            'Records' => $asset->record_count === null ? 'Unknown' : number_format($asset->record_count),
            'Exposure' => $asset->exposure?->getLabel() ?? 'Unknown',
            'Sensitivity' => $asset->sensitivity === null ? 'Unknown' : (string) $asset->sensitivity,
        ], ['index' => $risk['index'], 'band' => $risk['band']]);

        if ($asset->owner !== null) {
            $id = 'user:'.$asset->owner->getKey();
            $this->addNode($nodes, $id, $asset->owner->name, 'user');
            $this->addEdge($edges, $id, $center, 'OWNS', 'declared');
        }

        if ($asset->asset !== null) {
            $id = 'asset:'.$asset->asset->getKey();
            $this->addNode($nodes, $id, $asset->asset->name, 'asset');
            $this->addEdge($edges, $id, $center, 'HOSTS', 'declared');
        }

        if ($asset->application !== null) {
            $id = 'application:'.$asset->application->getKey();
            $this->addNode($nodes, $id, $asset->application->name, 'application');
            $this->addEdge($edges, $id, $center, 'PROCESSES', 'declared');
        }

        if ($asset->classification !== null) {
            $id = 'classification:'.$asset->classification->getKey();
            $this->addNode($nodes, $id, $asset->classification->label, 'classification');
            $this->addEdge($edges, $center, $id, 'CLASSIFIED_AS', 'declared');
        }

        foreach ($asset->vendors->take(self::RELATION_LIMIT) as $vendor) {
            $pivot = $vendor->getRelation('pivot');
            $purpose = $pivot instanceof Pivot ? $pivot->getAttribute('purpose') : null;
            $id = 'vendor:'.$vendor->getKey();
            $this->addNode($nodes, $id, $vendor->name, 'vendor', [
                'Purpose' => is_string($purpose) && $purpose !== '' ? $purpose : 'Unknown',
            ]);
            $this->addEdge($edges, $center, $id, 'SHARED_WITH', 'declared');
        }

        if ($asset->vendors->count() > self::RELATION_LIMIT) {
            $truncated = true;
        }

        foreach ($asset->implementations->take(self::RELATION_LIMIT) as $implementation) {
            $implementationId = 'implementation:'.$implementation->getKey();
            $this->addNode($nodes, $implementationId, $implementation->title, 'implementation');
            $this->addEdge($edges, $center, $implementationId, 'PROTECTED_BY', 'declared');

            foreach ($implementation->controls->take(self::RELATION_LIMIT) as $control) {
                $controlId = 'control:'.$control->getKey();
                $this->addNode($nodes, $controlId, $control->code, 'control');
                $this->addEdge($edges, $implementationId, $controlId, 'IMPLEMENTS', 'declared');

                if ($control->standard !== null) {
                    $standardId = 'standard:'.$control->standard->getKey();
                    $this->addNode($nodes, $standardId, $control->standard->code, 'framework');
                    $this->addEdge($edges, $controlId, $standardId, 'SATISFIES', 'declared');
                }
            }
        }

        if ($asset->implementations->count() > self::RELATION_LIMIT) {
            $truncated = true;
        }

        foreach ($asset->risks->take(self::RELATION_LIMIT) as $linkedRisk) {
            $riskOwner = $linkedRisk->owner;
            $id = 'risk:'.$linkedRisk->getKey();
            $this->addNode($nodes, $id, $linkedRisk->name, 'risk', [
                'Residual' => (string) ($linkedRisk->residual_risk ?? 'Unknown'),
                'Owner' => $riskOwner instanceof User ? $riskOwner->name : 'Unowned',
            ]);
            $this->addEdge($edges, $center, $id, 'AFFECTED_BY', 'declared');
        }

        if ($asset->risks->count() > self::RELATION_LIMIT) {
            $truncated = true;
        }

        foreach ($asset->flows->take(self::RELATION_LIMIT) as $flow) {
            $source = $flow->source;
            $target = $flow->target;

            if ($source === null || $target === null) {
                continue;
            }

            $sourceId = DataFlow::nodeTypeKey($flow->source_type).':'.$flow->source_id;
            $targetId = DataFlow::nodeTypeKey($flow->target_type).':'.$flow->target_id;

            $this->addNode($nodes, $sourceId, $flow->sourceLabel(), DataFlow::nodeTypeKey($flow->source_type));
            $this->addNode($nodes, $targetId, $flow->targetLabel(), DataFlow::nodeTypeKey($flow->target_type));

            $this->addEdge(
                $edges,
                $sourceId,
                $targetId,
                'FLOWS_TO',
                $flow->provenance?->value ?? 'declared',
                [
                    'records' => $flow->records_per_month,
                    'encrypted' => $flow->encrypted,
                    'frequency' => $flow->frequency?->value,
                    'method' => $flow->method?->value,
                ],
                'flow:'.$flow->getKey(),
            );
        }

        if ($asset->flows->count() > self::RELATION_LIMIT) {
            $truncated = true;
        }

        return [
            'demo' => false,
            'center' => $center,
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'truncated' => $truncated,
        ];
    }

    /**
     * A fixed, clearly labelled teaching estate. It is not read from or written
     * to the register, and it must never be rendered without the demo banner.
     *
     * @return array{
     *     demo: bool,
     *     center: string|null,
     *     nodes: list<array{id: string, label: string, type: string, risk?: array{index: int|null, band: string}, meta?: array<string, string>}>,
     *     edges: list<array{id: string, source: string, target: string, relation: string, provenance: string, label: string}>,
     *     truncated: bool
     * }
     */
    public function demo(): array
    {
        $nodes = [];
        $edges = [];

        foreach ([
            ['CUSTOMER-DB', 'Customer database', 'data_asset', 88, 'critical'],
            ['EMPLOYEE-DB', 'Employee records', 'data_asset', 84, 'elevated'],
            ['MARKETING-DB', 'Marketing contacts', 'data_asset', 48, 'moderate'],
            ['FIN-DB', 'Financial transactions', 'data_asset', 77, 'elevated'],
            ['CRM', 'CRM application', 'application', null, null],
            ['PAYROLL', 'Payroll system', 'application', null, null],
            ['MARKETING', 'Marketing platform', 'application', null, null],
            ['SRV-CRM', 'CRM server', 'asset', null, null],
            ['SRV-SQL', 'SQL database server', 'asset', null, null],
            ['SRV-FILE', 'File server', 'asset', null, null],
            ['SRV-BACKUP', 'Backup appliance', 'asset', null, null],
            ['LAP-1003', 'HR laptop', 'device', null, null],
            ['VND-SALESFORCE', 'Salesforce', 'vendor', null, null],
            ['VND-MAILCHIMP', 'Mailchimp', 'vendor', null, null],
            ['CTRL-MFA', 'MFA', 'control', null, null],
            ['CTRL-ENC', 'Encryption', 'control', null, null],
            ['CTRL-REVIEW', 'Access reviews', 'control', null, null],
            ['CTRL-BACKUP', 'Backup testing', 'control', null, null],
            ['RISK-VENDOR', 'Vendor access risk', 'risk', null, null],
            ['RISK-PERM', 'Excessive permissions', 'risk', null, null],
            ['ISO27001', 'ISO 27001', 'framework', null, null],
            ['SOC2', 'SOC 2', 'framework', null, null],
            ['PIPEDA', 'PIPEDA', 'framework', null, null],
        ] as [$id, $label, $type, $index, $band]) {
            $this->addNode(
                $nodes,
                $id,
                $label,
                $type,
                [],
                $index === null ? null : ['index' => $index, 'band' => (string) $band],
            );
        }

        foreach ([
            ['LAP-1003', 'SRV-FILE', 'CONNECTS_TO'],
            ['SRV-CRM', 'CUSTOMER-DB', 'STORES'],
            ['SRV-SQL', 'FIN-DB', 'STORES'],
            ['SRV-FILE', 'EMPLOYEE-DB', 'STORES'],
            ['MARKETING', 'MARKETING-DB', 'STORES'],
            ['SRV-CRM', 'CRM', 'RUNS'],
            ['CRM', 'CUSTOMER-DB', 'PROCESSES'],
            ['PAYROLL', 'EMPLOYEE-DB', 'PROCESSES'],
            ['CUSTOMER-DB', 'VND-SALESFORCE', 'SHARED_WITH'],
            ['MARKETING-DB', 'VND-MAILCHIMP', 'SHARED_WITH'],
            ['CUSTOMER-DB', 'CTRL-MFA', 'PROTECTED_BY'],
            ['CUSTOMER-DB', 'CTRL-ENC', 'PROTECTED_BY'],
            ['EMPLOYEE-DB', 'CTRL-REVIEW', 'PROTECTED_BY'],
            ['FIN-DB', 'CTRL-BACKUP', 'PROTECTED_BY'],
            ['CUSTOMER-DB', 'RISK-VENDOR', 'AFFECTED_BY'],
            ['CUSTOMER-DB', 'RISK-PERM', 'AFFECTED_BY'],
            ['EMPLOYEE-DB', 'RISK-PERM', 'AFFECTED_BY'],
            ['CTRL-MFA', 'ISO27001', 'SATISFIES'],
            ['CTRL-ENC', 'ISO27001', 'SATISFIES'],
            ['CTRL-ENC', 'SOC2', 'SATISFIES'],
            ['CTRL-REVIEW', 'SOC2', 'SATISFIES'],
            ['CUSTOMER-DB', 'PIPEDA', 'GOVERNED_BY'],
        ] as [$source, $target, $relation]) {
            $this->addEdge($edges, $source, $target, $relation, 'demo');
        }

        return [
            'demo' => true,
            'center' => 'CUSTOMER-DB',
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'truncated' => false,
        ];
    }

    /**
     * Sankey data for the flows attached to one dataset. A flow without a
     * measured volume is returned in `unknown`, never drawn as a zero link.
     *
     * @return array{
     *     nodes: list<array{name: string}>,
     *     links: list<array{source: string, target: string, value: int}>,
     *     unknown: list<array{name: string, source: string, target: string}>
     * }
     */
    public function flowsForAsset(DataAsset $asset): array
    {
        $flows = DataFlow::query()
            ->where('data_asset_id', $asset->getKey())
            ->active()
            ->with(['source', 'target'])
            ->orderBy('name')
            ->get();

        $nodes = [];
        $links = [];
        $unknown = [];

        foreach ($flows as $flow) {
            $source = $flow->sourceLabel();
            $target = $flow->targetLabel();

            if ($source === 'Unknown' || $target === 'Unknown') {
                $unknown[] = ['name' => $flow->name, 'source' => $source, 'target' => $target];

                continue;
            }

            if ($flow->records_per_month === null) {
                $unknown[] = ['name' => $flow->name, 'source' => $source, 'target' => $target];

                continue;
            }

            $sourceName = $source.' ('.DataFlow::nodeTypeLabel($flow->source_type).')';
            $targetName = $target.' ('.DataFlow::nodeTypeLabel($flow->target_type).')';

            $nodes[$sourceName] = ['name' => $sourceName];
            $nodes[$targetName] = ['name' => $targetName];
            $links[] = [
                'source' => $sourceName,
                'target' => $targetName,
                'value' => $flow->records_per_month,
            ];
        }

        return [
            'nodes' => array_values($nodes),
            'links' => $links,
            'unknown' => $unknown,
        ];
    }

    /**
     * Demo-only flow volumes for the Sankey. There is no flow source in OpenGRC
     * yet, so this is never shown as the organisation's own telemetry.
     *
     * @return array{nodes: list<array{name: string}>, links: list<array{source: string, target: string, value: int}>, unknown: list<array{name: string, source: string, target: string}>}
     */
    public function demoFlows(): array
    {
        return [
            'nodes' => [
                ['name' => 'Sales laptop'],
                ['name' => 'CRM application'],
                ['name' => 'Customer database'],
                ['name' => 'Salesforce'],
                ['name' => 'Mailchimp'],
                ['name' => 'Backup appliance'],
            ],
            'links' => [
                ['source' => 'Sales laptop', 'target' => 'CRM application', 'value' => 12_500],
                ['source' => 'CRM application', 'target' => 'Customer database', 'value' => 48_000],
                ['source' => 'Customer database', 'target' => 'Salesforce', 'value' => 24_000],
                ['source' => 'Customer database', 'target' => 'Mailchimp', 'value' => 7_500],
                ['source' => 'Customer database', 'target' => 'Backup appliance', 'value' => 225_000],
            ],
            'unknown' => [],
        ];
    }

    /**
     * @param  array<string, array{id: string, label: string, type: string, risk?: array{index: int|null, band: string}, meta?: array<string, string>}>  $nodes
     * @param  array<string, string>  $meta
     * @param  array{index: int|null, band: string}|null  $risk
     */
    private function addNode(
        array &$nodes,
        string $id,
        string $label,
        string $type,
        array $meta = [],
        ?array $risk = null,
    ): void {
        $node = [
            'id' => $id,
            'label' => $label,
            'type' => $type,
        ];

        if ($risk !== null) {
            $node['risk'] = $risk;
        }

        if ($meta !== []) {
            $node['meta'] = $meta;
        }

        $nodes[$id] = $node;
    }

    /**
     * @param  array<string, array{id: string, source: string, target: string, relation: string, provenance: string, label: string, records?: int|null, encrypted?: bool|null, frequency?: string|null, method?: string|null}>  $edges
     * @param  array{records?: int|null, encrypted?: bool|null, frequency?: string|null, method?: string|null}  $extra
     */
    private function addEdge(
        array &$edges,
        string $source,
        string $target,
        string $relation,
        string $provenance,
        array $extra = [],
        ?string $edgeId = null,
    ): void {
        $id = $edgeId ?? $source.'->'.$target.':'.$relation;

        $edges[$id] = [
            'id' => $id,
            'source' => $source,
            'target' => $target,
            'relation' => $relation,
            'provenance' => $provenance,
            'label' => $relation,
            ...$extra,
        ];
    }
}
