<?php

namespace App\Console\Commands;

use App\Services\CommandCentre\ServiceProbe;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:command-centre:probe')]
class ProbeCommandCentreServices extends Command
{
    protected $signature = 'opengrc:command-centre:probe';

    protected $description = 'Probe the allowlisted command centre service health endpoints and store snapshots';

    public function handle(ServiceProbe $probe): int
    {
        $results = $probe->probeAll();
        $counts = ['healthy' => 0, 'degraded' => 0, 'down' => 0];

        foreach ($results as $snapshot) {
            $counts[$snapshot->status] = ($counts[$snapshot->status] ?? 0) + 1;
        }

        $this->info(sprintf(
            'Probed %d service(s): %d healthy, %d degraded, %d down.',
            count($results),
            $counts['healthy'],
            $counts['degraded'],
            $counts['down'],
        ));

        return self::SUCCESS;
    }
}
