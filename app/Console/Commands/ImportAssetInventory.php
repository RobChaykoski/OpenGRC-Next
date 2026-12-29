<?php

namespace App\Console\Commands;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

class ImportAssetInventory extends Command
{
    protected $signature = 'opengrc:assets:import
                            {file? : Path to a Scanopy hosts JSON file (use - or omit to read stdin)}
                            {--dry-run : Report changes without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Upsert the asset register from a Scanopy hosts JSON export';

    /**
     * @var array<string, int>
     */
    private array $assetTypeIds = [];

    public function handle(): int
    {
        $path = $this->argument('file');
        $raw = ($path === null || $path === '' || $path === '-')
            ? (string) stream_get_contents(STDIN)
            : ($this->fileExists((string) $path) ? (string) file_get_contents((string) $path) : '');

        if (trim($raw) === '') {
            $this->error('No asset inventory JSON was provided.');

            return self::FAILURE;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $this->error('The inventory is not valid JSON: '.$exception->getMessage());

            return self::FAILURE;
        }

        $hosts = is_array($decoded) && array_key_exists('data', $decoded)
            ? $decoded['data']
            : $decoded;

        if (! is_array($hosts) || ! array_is_list($hosts)) {
            $this->error('The inventory must be a JSON list of Scanopy hosts.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $ownerId = User::query()->where('email', 'rob@swocts.com')->value('id');
        $this->loadAssetTypes();
        $index = $this->assetIndex();
        $result = [
            'hosts_seen' => count($hosts),
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'dry_run' => $dryRun,
        ];

        foreach ($hosts as $host) {
            if (! is_array($host)) {
                $result['skipped']++;

                continue;
            }

            $data = $this->hostData($host);

            if ($data['name'] === null) {
                $result['skipped']++;

                continue;
            }

            $match = $this->findAsset($data, $index);

            if ($match === null) {
                $result['created']++;

                if ($dryRun) {
                    continue;
                }

                $asset = new Asset;
                $asset->fill([
                    'asset_tag' => $this->uniqueAssetTag($data, $index),
                    'name' => $data['name'],
                    'hostname' => $data['hostname'],
                    'ip_address' => $data['ip'],
                    'mac_address' => $data['mac'],
                    'operating_system' => $data['operating_system'],
                    'os_version' => $data['os_version'],
                    'manufacturer' => $data['manufacturer'],
                    'model' => $data['model'],
                    'asset_type_id' => $this->assetTypeId($data['device_type']),
                    'category_id' => $this->categoryId(),
                    'status_id' => 18,
                    'assigned_to_user_id' => $ownerId,
                    'notes' => $this->notes($data),
                    'is_active' => true,
                ]);
                $asset->save();
                $index = $this->addToIndex($index, $asset);
            } else {
                $asset = $match;
                $asset->fill($this->missingUpdates($asset, $data, $ownerId));

                if ($asset->isDirty()) {
                    $result['updated']++;

                    if (! $dryRun) {
                        $asset->save();
                    }
                } else {
                    $result['unchanged']++;
                }
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $result),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));
        } else {
            $this->table(
                ['Metric', 'Value'],
                [
                    ['Hosts seen', $result['hosts_seen']],
                    ['Assets created', $result['created']],
                    ['Assets updated', $result['updated']],
                    ['Assets unchanged', $result['unchanged']],
                    ['Hosts skipped', $result['skipped']],
                    ['Dry run', $dryRun ? 'yes' : 'no'],
                ]
            );

            if ($dryRun) {
                $this->comment('Dry run: nothing was written.');
            }
        }

        return self::SUCCESS;
    }

    private function fileExists(string $path): bool
    {
        return is_file($path) && is_readable($path);
    }

    /**
     * @param  array<string, mixed>  $host
     * @return array<string, mixed>
     */
    private function hostData(array $host): array
    {
        $ips = [];
        $mac = null;

        foreach ((array) ($host['ip_addresses'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $ip = $entry['ip_address'] ?? $entry['ip'] ?? null;

            if (is_string($ip) && $ip !== '' && ! str_starts_with($ip, '127.')) {
                $ips[] = $ip;
            }

            if ($mac === null) {
                $mac = $this->nonEmpty($entry['mac_address'] ?? null)
                    ?? $this->nonEmpty($entry['mac'] ?? null);
            }
        }

        if ($mac === null) {
            foreach ((array) ($host['interfaces'] ?? []) as $interface) {
                if (is_array($interface) && ($candidate = $this->nonEmpty($interface['mac_address'] ?? $interface['mac'] ?? null)) !== null) {
                    $mac = $candidate;
                    break;
                }
            }
        }

        $os = is_array($host['os'] ?? null) ? $host['os'] : [];
        $ip = $ips[0] ?? null;
        $name = $this->nonEmpty($host['display_name'] ?? null)
            ?? $this->nonEmpty($host['name'] ?? null)
            ?? $this->nonEmpty($host['hostname'] ?? null)
            ?? $ip;
        $hostname = $this->nonEmpty($host['hostname'] ?? null)
            ?? ($this->nonEmpty($host['name'] ?? null) !== null && filter_var($host['name'], FILTER_VALIDATE_IP) === false
                ? $this->nonEmpty($host['name'])
                : null);

        $services = [];
        foreach ((array) ($host['services'] ?? []) as $service) {
            if (is_array($service) && ($serviceName = $this->nonEmpty($service['name'] ?? null)) !== null) {
                $services[$serviceName] = true;
            }
        }

        return [
            'name' => $name,
            'hostname' => $hostname,
            'ip' => $ip,
            'mac' => $mac,
            'operating_system' => $this->nonEmpty($os['name'] ?? null) ?? $this->nonEmpty($os['family'] ?? null),
            'os_version' => $this->nonEmpty($os['version'] ?? null),
            'manufacturer' => $this->nonEmpty($host['manufacturer'] ?? null),
            'model' => $this->nonEmpty($host['model'] ?? null),
            'device_type' => $this->nonEmpty($host['device_type'] ?? null) ?? 'Unidentified',
            'services' => array_keys($services),
            'os' => $os,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, Asset>  $index
     */
    private function findAsset(array $data, array $index): ?Asset
    {
        $keys = array_filter([
            $data['ip'],
            $data['hostname'],
            $data['name'],
        ], fn (mixed $value): bool => is_string($value) && trim($value) !== '');

        foreach ($keys as $key) {
            $normalized = $this->normalizeKey($key);

            if (isset($index[$normalized])) {
                return $index[$normalized];
            }

            $withoutLocal = preg_replace('/\.local$/i', '', $normalized) ?? $normalized;

            if (isset($index[$withoutLocal])) {
                return $index[$withoutLocal];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function missingUpdates(Asset $asset, array $data, ?int $ownerId): array
    {
        $updates = [];

        foreach ([
            'ip_address' => $data['ip'],
            'hostname' => $data['hostname'],
            'mac_address' => $data['mac'],
            'operating_system' => $data['operating_system'],
            'os_version' => $data['os_version'],
            'manufacturer' => $data['manufacturer'],
            'model' => $data['model'],
        ] as $field => $value) {
            if ($value !== null && trim((string) ($asset->{$field} ?? '')) === '') {
                $updates[$field] = $value;
            }
        }

        if (trim((string) ($asset->notes ?? '')) === '') {
            $updates['notes'] = $this->notes($data);
        }

        if ($ownerId !== null && $asset->assigned_to_user_id === null) {
            $updates['assigned_to_user_id'] = $ownerId;
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notes(array $data): string
    {
        $services = array_slice($data['services'], 0, 8);
        $suffix = $services === [] ? '' : '; services: '.implode(', ', $services);

        return 'Discovered by Scanopy; device type: '.$data['device_type'].$suffix.'.';
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, Asset>  $index
     */
    private function uniqueAssetTag(array $data, array $index): string
    {
        $base = $data['hostname'] ?? $data['name'];

        if ($base === null || $base === '' || filter_var($base, FILTER_VALIDATE_IP) !== false) {
            $base = 'SCAN-'.str_replace('.', '-', (string) ($data['ip'] ?? 'unknown'));
        }

        $base = trim((string) preg_replace('/\s+/', '-', $base));
        $base = substr($base, 0, 200);
        $candidate = $base;
        $counter = 2;

        while (isset($index[$this->normalizeKey($candidate)])) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * @return array<string, Asset>
     */
    private function assetIndex(): array
    {
        $index = [];

        foreach (Asset::query()->get() as $asset) {
            $index = $this->addToIndex($index, $asset);
        }

        return $index;
    }

    /**
     * @param  array<string, Asset>  $index
     * @return array<string, Asset>
     */
    private function addToIndex(array $index, Asset $asset): array
    {
        foreach (['ip_address', 'hostname', 'name', 'asset_tag'] as $field) {
            $value = $asset->{$field};

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $key = $this->normalizeKey($value);

            if (! isset($index[$key])) {
                $index[$key] = $asset;
            }
        }

        return $index;
    }

    private function normalizeKey(string $value): string
    {
        return strtolower(trim($value));
    }

    private function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function loadAssetTypes(): void
    {
        foreach ([
            'server' => 'server',
            'laptop' => 'laptop',
            'desktop' => 'desktop',
            'network-equipment' => 'network-equipment',
            'phone' => 'phone',
            'tablet' => 'tablet',
            'other' => 'other',
        ] as $label => $slug) {
            $this->assetTypeIds[$label] = (int) (Taxonomy::query()->where('slug', $slug)->value('id') ?? 0);
        }
    }

    private function assetTypeId(string $deviceType): ?int
    {
        $slug = match (strtolower($deviceType)) {
            'server', 'hypervisor' => 'server',
            'laptop' => 'laptop',
            'desktop', 'workstation' => 'desktop',
            'firewall', 'router', 'switch' => 'network-equipment',
            'mobile', 'phone' => 'phone',
            'tablet' => 'tablet',
            default => 'other',
        };

        $id = $this->assetTypeIds[$slug] ?? 0;

        return $id > 0 ? $id : null;
    }

    private function categoryId(): ?int
    {
        $id = (int) (Taxonomy::query()->where('slug', 'asset-category-hardware')->value('id') ?? 0);

        return $id > 0 ? $id : null;
    }
}
