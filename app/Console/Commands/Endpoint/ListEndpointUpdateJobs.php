<?php

namespace App\Console\Commands\Endpoint;

use App\Models\EndpointUpdateJob;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:update-job:list')]
class ListEndpointUpdateJobs extends Command
{
    protected $signature = 'opengrc:endpoint:update-job:list
                            {--client= : Filter by client id}
                            {--asset= : Filter by asset identifier}
                            {--status= : Filter by job status}
                            {--limit=100 : Maximum jobs to list}';

    protected $description = 'List endpoint update jobs and approval status';

    public function handle(): int
    {
        $query = EndpointUpdateJob::query()->orderByDesc('id');
        if ($this->option('client')) {
            $query->where('client_id', trim((string) $this->option('client')));
        }
        if ($this->option('asset')) {
            $query->where('asset_identifier', strtolower(trim((string) $this->option('asset'))));
        }
        if ($this->option('status')) {
            $query->where('status', trim((string) $this->option('status')));
        }
        $limit = max(1, min(500, (int) $this->option('limit')));
        $jobs = $query->limit($limit)->get();

        $rows = $jobs->map(fn (EndpointUpdateJob $job): array => [
            $job->getKey(),
            $job->client_id,
            $job->asset_identifier,
            $job->kind,
            implode(', ', $job->identifiers ?? []),
            $job->status,
            $job->requested_by ?? '',
            $job->decided_by ?? '',
            $job->maintenance_after?->toDateTimeString() ?? '',
            $job->maintenance_before?->toDateTimeString() ?? '',
        ])->all();

        $this->table(
            ['ID', 'Client', 'Asset', 'Kind', 'Identifiers', 'Status', 'Requested by', 'Decided by', 'Window after', 'Window before'],
            $rows,
        );
        $this->line('Jobs: '.count($rows));

        return self::SUCCESS;
    }
}
