<?php

namespace App\Console\Commands\Endpoint;

use App\Models\EndpointPolicyBundle;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:policy:list')]
class ListEndpointPolicyBundles extends Command
{
    protected $signature = 'opengrc:endpoint:policy:list
                            {--limit=20 : Maximum policy bundles to list}';

    protected $description = 'List published signed endpoint policy bundles';

    public function handle(): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $bundles = EndpointPolicyBundle::query()
            ->with('creator')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $rows = $bundles->map(fn (EndpointPolicyBundle $bundle): array => [
            $bundle->getKey(),
            $bundle->version,
            $bundle->payload_sha256,
            (string) ($bundle->envelope['schema'] ?? ''),
            $bundle->published_at?->toDateTimeString() ?? '',
            $bundle->creator?->email ?? '',
        ])->all();

        $this->table(['ID', 'Version', 'Payload SHA-256', 'Schema', 'Published', 'Created by'], $rows);
        if ($bundles->isEmpty()) {
            $this->warn('No endpoint policy bundle has been published.');
        }

        return self::SUCCESS;
    }
}
