<?php

namespace App\Console\Commands;

use App\Services\Evidence\CyberRange\OpenCyberRangeTrainingMapImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportOpenCyberRangeTrainingMap extends Command
{
    private const MAX_BYTES = 16 * 1024 * 1024;

    protected $signature = 'opengrc:cyberrange:training-map
                            {path? : OpenCyberRange opengrc-training-map.json file (use - or omit for stdin)}
                            {--source=OpenCyberRange : Evidence source name}
                            {--sha256= : Expected SHA-256 of the exact file bytes}
                            {--allow-unhashed : Store the map as low confidence without a file hash}
                            {--adopt-controls : Create missing SMALLBIZ controls as a draft standard before linking}
                            {--dry-run : Validate and report without writing}
                            {--json : Emit the report as JSON}';

    protected $description = 'Import the OpenCyberRange training-to-control map into OpenGRC evidence';

    public function handle(OpenCyberRangeTrainingMapImporter $importer): int
    {
        $source = trim((string) $this->option('source'));

        if ($source === '') {
            $this->error('The source name cannot be empty.');

            return self::FAILURE;
        }

        $path = $this->argument('path');
        $json = null;

        if ($path === null || $path === '' || $path === '-') {
            $json = stream_get_contents(STDIN);

            if ($json === false) {
                $this->error('The training map could not be read from stdin.');

                return self::FAILURE;
            }
        } else {
            if (! is_file($path) || ! is_readable($path)) {
                $this->error('The training map path is not a readable file.');

                return self::FAILURE;
            }

            if ((int) filesize($path) > self::MAX_BYTES) {
                $this->error('The training map file is larger than 16 MB.');

                return self::FAILURE;
            }

            $json = file_get_contents($path);

            if ($json === false) {
                $this->error('The training map file could not be read.');

                return self::FAILURE;
            }
        }

        if (strlen($json) > self::MAX_BYTES) {
            $this->error('The training map is larger than 16 MB.');

            return self::FAILURE;
        }

        try {
            $result = $importer->import(
                $json,
                $source,
                filled($this->option('sha256')) ? (string) $this->option('sha256') : null,
                (bool) $this->option('allow-unhashed'),
                (bool) $this->option('adopt-controls'),
                (bool) $this->option('dry-run'),
            );
        } catch (Throwable $exception) {
            $this->error('OpenCyberRange training-map import failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->report($result);
        }

        return $result['failed'] > 0 || $result['errors'] !== []
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result): void
    {
        $this->table(
            ['Field', 'Value'],
            [
                ['Source', $result['source']],
                ['Schema', $result['schema'] ?? '—'],
                ['Controls', $result['controls']],
                ['Labs', $result['labs']],
                ['Evidence created', $result['created']],
                ['Duplicates', $result['duplicate']],
                ['Failed', $result['failed']],
                ['Controls linked', $result['controls_linked']],
                ['Controls created', $result['controls_created']],
                ['Controls missing', $result['controls_missing']],
                ['Hash verified', $result['hash_verified'] ? 'yes' : 'no'],
                ['Dry run', $result['dry_run'] ? 'yes' : 'no'],
            ]
        );

        foreach (array_slice($result['warnings'], 0, 10) as $warning) {
            $this->warn($warning);
        }

        foreach (array_slice($result['errors'], 0, 10) as $error) {
            $this->error($error);
        }

        if ($result['errors'] === [] && $result['failed'] === 0) {
            $this->info($result['dry_run'] ? 'Validation completed; nothing was written.' : 'OpenCyberRange training map imported.');
        }
    }
}
