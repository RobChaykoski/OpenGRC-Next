<?php

namespace App\Console\Commands;

use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Catalog\OpenMetadataCatalogSync;
use App\Services\Evidence\SourceConfigurationResolver;
use Illuminate\Console\Command;
use Throwable;

class SyncOpenMetadataCatalog extends Command
{
    protected $signature = 'opengrc:openmetadata:sync
                            {--source= : Evidence source id or name (defaults to the first enabled OpenMetadata source)}
                            {--dry-run : Report changes without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Mirror OpenMetadata tables into OpenGRC data assets and database-service applications';

    public function handle(OpenMetadataCatalogSync $sync): int
    {
        $source = $this->resolveSource();

        if (! $source instanceof EvidenceSource) {
            $this->error('No OpenMetadata evidence source is configured.');

            return self::FAILURE;
        }

        try {
            $resolved = app(SourceConfigurationResolver::class)->resolve($source);
            $result = $sync->sync($resolved, (bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            $this->error('OpenMetadata catalog sync failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $result),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['Source', $result['source']],
                ['Services seen', $result['services_seen']],
                ['Tables seen', $result['tables_seen']],
                ['Data assets created', $result['data_assets']['created']],
                ['Data assets updated', $result['data_assets']['updated']],
                ['Data assets unchanged', $result['data_assets']['unchanged']],
                ['Data assets deactivated', $result['data_assets']['deactivated']],
                ['Applications created', $result['applications']['created']],
                ['Applications updated', $result['applications']['updated']],
                ['Classified tables', $result['classified']],
                ['Unclassified tables', $result['unclassified']],
                ['Owners matched', $result['owners_matched']],
                ['Owners unmatched', $result['owners_unmatched']],
                ['Tables linked to asset', $result['linked_assets']],
                ['Tables linked to application', $result['linked_applications']],
                ['Dry run', $result['dry_run'] ? 'yes' : 'no'],
            ]
        );

        if ($result['unresolved_owner_names'] !== []) {
            $this->warn('Unresolved OpenMetadata owners: '.implode(', ', $result['unresolved_owner_names']));
        }

        if ($this->option('dry-run')) {
            $this->comment('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }

    private function resolveSource(): ?EvidenceSource
    {
        $option = $this->option('source');
        $query = EvidenceSource::query()->where('type', EvidenceSourceType::OpenMetadata);

        if ($option !== null && $option !== '') {
            return ctype_digit((string) $option)
                ? $query->find((int) $option)
                : $query->where('name', (string) $option)->first();
        }

        return $query->where('enabled', true)->orderBy('id')->first()
            ?? $query->orderBy('id')->first();
    }
}
