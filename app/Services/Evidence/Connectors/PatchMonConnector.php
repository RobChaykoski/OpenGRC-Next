<?php

namespace App\Services\Evidence\Connectors;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * PatchMon pull connector (ADR 0009).
 *
 * Reads hosts, package statistics, system state, package reports, and the agent
 * queue over scoped Basic Authentication. Every request is GET; the read-only
 * HTTP macro refuses anything else.
 *
 * The record status is informational. The authoritative control state comes
 * from validation rules, which may map the same patch evidence to SI-2, A.8.8,
 * CC7.1, or any other framework in the catalog.
 */
class PatchMonConnector implements EvidenceConnector
{
    public const EVIDENCE_TYPE = 'patch-compliance';

    public const PATCH_POLICY_EVIDENCE_TYPE = 'patch-policy';

    private const LOGIN_PATH = '/api/v1/auth/login';

    private const POLICIES_PATH = '/api/v1/patching/policies';

    private const HOST_GROUPS_PATH = '/api/v1/host-groups';

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::Patchmon;
    }

    public function collect(EvidenceSource $source): iterable
    {
        $collectPolicies = $this->collectPatchPolicies($source);

        if ($collectPolicies) {
            $this->policyCredentials($source);
        }

        $client = $this->client($source);
        $hostsPayload = $this->get($client, '/hosts');
        $hosts = $hostsPayload['hosts'] ?? [];

        if (! is_array($hosts)) {
            throw new InvalidArgumentException('PatchMon returned an invalid hosts payload.');
        }

        $hostNames = [];

        foreach ($hosts as $host) {
            if (! is_array($host)) {
                continue;
            }

            $hostId = $this->string($host['id'] ?? null);

            if ($hostId === null) {
                continue;
            }

            $hostname = $this->string($host['hostname'] ?? null) ?? $hostId;
            $hostNames[$hostId] = $this->string($host['friendly_name'] ?? null) ?? $hostname;

            try {
                $stats = $this->get($client, "/hosts/{$hostId}/stats");
                $system = $this->get($client, "/hosts/{$hostId}/system");
                $reports = $this->get($client, "/hosts/{$hostId}/package_reports");
                $queue = $this->get($client, "/hosts/{$hostId}/agent_queue");
            } catch (Throwable $exception) {
                yield $this->unknown($source, $host, $hostname, $exception->getMessage());

                continue;
            }

            if (! is_numeric($stats['security_updates'] ?? null) || ! is_numeric($stats['outdated_packages'] ?? null)) {
                yield $this->unknown($source, $host, $hostname, 'PatchMon returned no package statistics for this host.');

                continue;
            }

            yield $this->normalise($source, $host, $hostname, $stats, $system, $reports, $queue);
        }

        if ($collectPolicies) {
            foreach ($this->collectPatchPoliciesEvidence($source, $hostNames) as $record) {
                yield $record;
            }
        }
    }

    protected function client(EvidenceSource $source): PendingRequest
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $baseUrl = $configuration['base_url'] ?? null;
        $username = $configuration['username'] ?? null;
        $password = $configuration['password'] ?? null;

        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The PatchMon source needs a valid API base URL.');
        }

        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('The PatchMon base URL must use http or https.');
        }

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new InvalidArgumentException('The PatchMon source needs a username and password.');
        }

        return Http::grcReadOnly(rtrim($baseUrl, '/'))
            ->withBasicAuth($username, $password)
            ->acceptJson()
            ->timeout((int) ($configuration['timeout'] ?? 15))
            ->connectTimeout(5);
    }

    /**
     * @return array<string, mixed>
     */
    protected function get(PendingRequest $client, string $path): array
    {
        $payload = $client->get($path)->throw()->json();

        if (! is_array($payload)) {
            throw new InvalidArgumentException("PatchMon returned a non-object payload for {$path}.");
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $host
     * @param  array<string, mixed>  $stats
     * @param  array<string, mixed>  $system
     * @param  array<string, mixed>  $reports
     * @param  array<string, mixed>  $queue
     */
    protected function normalise(
        EvidenceSource $source,
        array $host,
        string $hostname,
        array $stats,
        array $system,
        array $reports,
        array $queue,
    ): NormalisedEvidence {
        $latest = $this->latestReport($reports);
        $reportStatus = $this->string($latest['status'] ?? null);
        $collectedAt = $this->date($latest['date'] ?? null) ?? CarbonImmutable::now()->utc();

        $securityUpdates = $this->int($stats['security_updates'] ?? null);
        $outdatedPackages = $this->int($stats['outdated_packages'] ?? null);
        $needsReboot = (bool) ($system['needs_reboot'] ?? false);
        $queueStatus = is_array($queue['queue_status'] ?? null) ? $queue['queue_status'] : [];
        $queueFailed = $this->int($queueStatus['failed'] ?? null);
        $agentReporting = $reportStatus === 'success' && $queueFailed === 0;

        $status = match (true) {
            ! $agentReporting => ControlStatus::Unknown,
            $securityUpdates > 0, $needsReboot => ControlStatus::Failed,
            default => ControlStatus::Effective,
        };

        return new NormalisedEvidence(
            externalId: 'patchmon:'.$hostname,
            evidenceType: self::EVIDENCE_TYPE,
            status: $status,
            collectedAt: $collectedAt,
            payload: [
                'source' => 'patchmon',
                'host' => [
                    'id' => $this->string($host['id'] ?? null),
                    'hostname' => $hostname,
                    'friendlyName' => $this->string($host['friendly_name'] ?? null),
                    'ip' => $this->string($host['ip'] ?? null),
                    'groups' => $this->groups($host['host_groups'] ?? null),
                ],
                'securityUpdates' => $securityUpdates,
                'outdatedPackages' => $outdatedPackages,
                'totalInstalledPackages' => $this->int($stats['total_installed_packages'] ?? null),
                'needsReboot' => $needsReboot,
                'kernelVersion' => $this->string($system['kernel_version'] ?? null),
                'reportStatus' => $reportStatus,
                'reportAgeDays' => $this->ageDays($collectedAt),
                'agentReporting' => $agentReporting,
                'queue' => [
                    'active' => $this->int($queueStatus['active'] ?? null),
                    'waiting' => $this->int($queueStatus['waiting'] ?? null),
                    'failed' => $queueFailed,
                    'delayed' => $this->int($queueStatus['delayed'] ?? null),
                ],
                'capturedAt' => $collectedAt->toIso8601ZuluString(),
            ],
            assetIdentifier: $hostname,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $host
     */
    protected function unknown(
        EvidenceSource $source,
        array $host,
        string $hostname,
        string $error,
    ): NormalisedEvidence {
        return new NormalisedEvidence(
            externalId: 'patchmon:'.$hostname,
            evidenceType: self::EVIDENCE_TYPE,
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::now()->utc(),
            payload: [
                'source' => 'patchmon',
                'host' => [
                    'id' => $this->string($host['id'] ?? null),
                    'hostname' => $hostname,
                    'friendlyName' => $this->string($host['friendly_name'] ?? null),
                    'ip' => $this->string($host['ip'] ?? null),
                    'groups' => $this->groups($host['host_groups'] ?? null),
                ],
                'error' => $error,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $hostname,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $reports
     * @return array<string, mixed>
     */
    protected function latestReport(array $reports): array
    {
        $list = $reports['reports'] ?? [];

        if (! is_array($list)) {
            return [];
        }

        $latest = null;
        $latestDate = null;

        foreach ($list as $report) {
            if (! is_array($report)) {
                continue;
            }

            $date = $this->date($report['date'] ?? null);

            if ($date === null) {
                continue;
            }

            if ($latestDate === null || $date->greaterThan($latestDate)) {
                $latest = $report;
                $latestDate = $date;
            }
        }

        return is_array($latest) ? $latest : [];
    }

    protected function controlIdentifier(EvidenceSource $source): ?string
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $identifier = $configuration['control_identifier'] ?? null;

        return is_string($identifier) && trim($identifier) !== '' ? trim($identifier) : null;
    }

    /**
     * Optionally read PatchMon patch policies through its internal API.
     *
     * The integration API is deliberately host-scoped; policy reads need a
     * PatchMon user token from /api/v1/auth/login. That is a separate read-only
     * account, so it is opt-in and separate from the host API credential.
     *
     * @param  array<string, string>  $hostNames
     * @return array<int, NormalisedEvidence>
     */
    protected function collectPatchPoliciesEvidence(EvidenceSource $source, array $hostNames): array
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $baseUrl = $configuration['base_url'] ?? null;

        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The PatchMon source needs a valid API base URL.');
        }

        [$username, $password] = $this->policyCredentials($source);
        $root = $this->serverRoot($baseUrl);
        $caBundle = $this->caBundle($configuration);
        $timeout = (int) ($configuration['timeout'] ?? 15);

        try {
            $login = Http::grcAuthenticate($root, self::LOGIN_PATH, $caBundle)
                ->withOptions(['verify' => $caBundle ?? true])
                ->timeout($timeout)
                ->connectTimeout(5)
                ->post(self::LOGIN_PATH, [
                    'username' => $username,
                    'password' => $password,
                ]);

            $login->throw();

            $token = $login->json('token');

            if (! is_string($token) || $token === '') {
                throw new InvalidArgumentException('PatchMon did not return a session token for patch policies.');
            }

            $client = Http::grcReadOnly($root, $token, [], $caBundle)
                ->acceptJson()
                ->timeout($timeout)
                ->connectTimeout(5);

            $list = $client->get(self::POLICIES_PATH)->throw()->json();

            if (! is_array($list) || ! array_is_list($list)) {
                throw new InvalidArgumentException('PatchMon returned an invalid patch policies payload.');
            }

            $groupNames = $this->hostGroupNames($client);
            $policies = [];
            $latestUpdated = null;

            foreach ($list as $summary) {
                if (! is_array($summary) || ! is_string($summary['id'] ?? null)) {
                    continue;
                }

                $detail = $client->get(self::POLICIES_PATH.'/'.rawurlencode($summary['id']))->throw()->json();

                if (! is_array($detail)) {
                    continue;
                }

                $assignments = [];
                $rawAssignments = is_array($detail['assignments'] ?? null) ? $detail['assignments'] : [];

                foreach ($rawAssignments as $assignment) {
                    if (! is_array($assignment)) {
                        continue;
                    }

                    $targetType = $this->string($assignment['target_type'] ?? null) ?? 'unknown';
                    $targetId = $this->string($assignment['target_id'] ?? null);
                    $targetName = match ($targetType) {
                        'host' => $targetId !== null ? ($hostNames[$targetId] ?? null) : null,
                        'host_group' => $targetId !== null ? ($groupNames[$targetId] ?? null) : null,
                        default => null,
                    };

                    $assignments[] = [
                        'id' => $this->string($assignment['id'] ?? null),
                        'targetType' => $targetType,
                        'targetId' => $targetId,
                        'targetName' => $targetName,
                    ];
                }

                $exclusions = [];
                $rawExclusions = is_array($detail['exclusions'] ?? null) ? $detail['exclusions'] : [];

                foreach ($rawExclusions as $exclusion) {
                    if (! is_array($exclusion)) {
                        continue;
                    }

                    $exclusions[] = [
                        'id' => $this->string($exclusion['id'] ?? null),
                        'hostId' => $this->string($exclusion['host_id'] ?? null),
                        'friendlyName' => $this->string(data_get($exclusion, 'hosts.friendly_name')),
                        'hostname' => $this->string(data_get($exclusion, 'hosts.hostname')),
                    ];
                }

                $updatedAt = $this->date($detail['updated_at'] ?? null);

                if ($updatedAt !== null && ($latestUpdated === null || $updatedAt->greaterThan($latestUpdated))) {
                    $latestUpdated = $updatedAt;
                }

                $policies[] = [
                    'id' => $summary['id'],
                    'name' => $this->string($detail['name'] ?? $summary['name'] ?? null) ?? $summary['id'],
                    'description' => mb_substr($this->string($detail['description'] ?? null) ?? '', 0, 500),
                    'patchDelayType' => $this->string($detail['patch_delay_type'] ?? null),
                    'delayMinutes' => is_numeric($detail['delay_minutes'] ?? null) ? (int) $detail['delay_minutes'] : null,
                    'fixedTimeUtc' => $this->string($detail['fixed_time_utc'] ?? null),
                    'timezone' => $this->string($detail['timezone'] ?? null),
                    'assignmentCount' => count($assignments),
                    'exclusionCount' => count($exclusions),
                    'assignments' => $assignments,
                    'exclusions' => $exclusions,
                    'createdAt' => $this->string($detail['created_at'] ?? null),
                    'updatedAt' => $this->string($detail['updated_at'] ?? null),
                ];
            }

            usort($policies, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

            $assigned = count(array_filter($policies, static fn (array $policy): bool => $policy['assignmentCount'] > 0));
            $unassigned = count($policies) - $assigned;

            $status = match (true) {
                $policies === [] => ControlStatus::Unknown,
                $unassigned > 0 => ControlStatus::Failed,
                default => ControlStatus::Effective,
            };

            $collectedAt = $latestUpdated ?? CarbonImmutable::now()->utc();

            return [new NormalisedEvidence(
                externalId: 'patchmon:patch-policy',
                evidenceType: self::PATCH_POLICY_EVIDENCE_TYPE,
                status: $status,
                collectedAt: $collectedAt,
                payload: [
                    'source' => 'patchmon',
                    'policyCount' => count($policies),
                    'assignedPolicies' => $assigned,
                    'unassignedPolicies' => $unassigned,
                    'exclusionCount' => array_sum(array_column($policies, 'exclusionCount')),
                    'policies' => $policies,
                    'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
                ],
                controlIdentifier: $this->controlIdentifier($source),
            )];
        } catch (Throwable $exception) {
            return [new NormalisedEvidence(
                externalId: 'patchmon:patch-policy',
                evidenceType: self::PATCH_POLICY_EVIDENCE_TYPE,
                status: ControlStatus::Unknown,
                collectedAt: CarbonImmutable::now()->utc(),
                payload: [
                    'source' => 'patchmon',
                    'error' => $exception->getMessage(),
                    'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
                ],
                controlIdentifier: $this->controlIdentifier($source),
            )];
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function policyCredentials(EvidenceSource $source): array
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $username = $configuration['patching_username'] ?? null;
        $password = $configuration['patching_password'] ?? null;

        if (! is_string($username) || trim($username) === ''
            || ! is_string($password) || $password === '') {
            throw new InvalidArgumentException(
                'PatchMon patch policy collection needs a read-only PatchMon username and password.'
            );
        }

        return [trim($username), $password];
    }

    protected function collectPatchPolicies(EvidenceSource $source): bool
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $value = $configuration['collect_patch_policies'] ?? false;

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    protected function serverRoot(string $baseUrl): string
    {
        $base = rtrim(trim($baseUrl), '/');

        return (string) preg_replace('#/api/v1/api$#', '', $base);
    }

    protected function caBundle(array $configuration): ?string
    {
        $value = $configuration['ca_bundle'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return array<string, string>
     */
    protected function hostGroupNames(PendingRequest $client): array
    {
        try {
            $payload = $client->get(self::HOST_GROUPS_PATH)->throw()->json();
        } catch (Throwable) {
            return [];
        }

        if (! is_array($payload)) {
            return [];
        }

        $names = [];

        foreach ($payload as $group) {
            if (! is_array($group) || ! is_string($group['id'] ?? null) || ! is_string($group['name'] ?? null)) {
                continue;
            }

            $names[$group['id']] = $group['name'];
        }

        return $names;
    }

    protected function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    protected function ageDays(CarbonImmutable $collectedAt): int
    {
        return max(0, (int) floor(abs($collectedAt->diffInDays(CarbonImmutable::now()))));
    }

    /**
     * @return array<int, string>
     */
    protected function groups(mixed $groups): array
    {
        if (! is_array($groups)) {
            return [];
        }

        $names = [];

        foreach ($groups as $group) {
            $name = is_array($group) ? $this->string($group['name'] ?? null) : null;

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    protected function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    protected function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
