<?php

namespace App\Console\Commands\Endpoint;

use App\Models\EndpointDevice;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:devices')]
class ListEndpointDevices extends Command
{
    protected $signature = 'opengrc:endpoint:devices
                            {--client= : Filter by client id}
                            {--status= : Filter by status (active or revoked)}
                            {--limit=100 : Maximum devices to list}';

    protected $description = 'List enrolled endpoint devices and credential status metadata';

    public function handle(): int
    {
        $query = EndpointDevice::query()->orderByDesc('id');
        if ($this->option('client')) {
            $query->where('client_id', trim((string) $this->option('client')));
        }
        if ($this->option('status')) {
            $query->where('status', trim((string) $this->option('status')));
        }
        $limit = max(1, min(500, (int) $this->option('limit')));
        $devices = $query->limit($limit)->get();

        $rows = $devices->map(fn (EndpointDevice $device): array => [
            $device->getKey(),
            $device->client_id,
            $device->asset_identifier,
            $device->hostname ?? '',
            $device->os ?? '',
            $device->status,
            $device->alg,
            $device->enrolled_at?->toDateTimeString() ?? '',
            $device->last_seen_at?->toDateTimeString() ?? '',
            $device->revoked_at?->toDateTimeString() ?? '',
        ])->all();

        $this->table(
            ['ID', 'Client', 'Asset', 'Hostname', 'OS', 'Status', 'Algorithm', 'Enrolled', 'Last seen', 'Revoked'],
            $rows,
        );
        $this->line('Devices: '.count($rows));

        return self::SUCCESS;
    }
}
