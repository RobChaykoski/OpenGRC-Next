<?php

namespace App\Services\Evidence\Connectors;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Wazuh SCA and host-monitoring pull connector (ADR 0009, ADR 0017).
 *
 * Wazuh's Security Configuration Assessment checks an agent against one or more
 * policies (CIS benchmark, PCI DSS, NIST, ...) and reports pass/fail/invalid
 * counts and a score. The connector emits one measurement per agent because the
 * validator reduces the latest record per asset: one record per policy would
 * silently discard every policy but the newest.
 *
 * It also reads the manager API's File Integrity Monitoring (FIM) last-scan
 * timestamp and Rootcheck scan summary when the read-only Wazuh user has
 * `syscheck:read` and `rootcheck:read`. Those capabilities are optional: a 403
 * or 404 (permission not granted or endpoint absent on this manager version)
 * skips only that capability for the rest of the run, while SCA collection
 * continues. Vulnerability-detector results are not on the Wazuh 4.x manager
 * API; they live in the Wazuh indexer and are not read by this connector.
 *
 * The manager API mints a short-lived JWT with a POST to one fixed path; every
 * data request is GET. A disconnected agent or an incomplete scan is Unknown,
 * never Effective.
 */
class WazuhConnector implements EvidenceConnector
{
    public const EVIDENCE_TYPE = 'sca-compliance';

    public const BASELINE_EVIDENCE_TYPE = 'sca-baseline';

    public const FIM_EVIDENCE_TYPE = 'fim-compliance';

    public const ROOTCHECK_EVIDENCE_TYPE = 'rootcheck-compliance';

    public const AUTHENTICATION_PATH = '/security/user/authenticate';

    /** A scan older than this is stale, not an Effective measurement. */
    public const FIM_STALE_DAYS = 2;

    public const ROOTCHECK_STALE_DAYS = 2;

    /** Page size Wazuh applies by default to list endpoints. */
    protected const PAGE_SIZE = 500;

    /** Bound a run so a misconfigured or enormous API cannot exhaust a worker. */
    protected const MAX_PAGES = 20;

    protected ?string $baseUrl = null;

    protected ?string $username = null;

    protected ?string $password = null;

    protected int $timeout = 15;

    protected ?string $token = null;

    protected ?string $caBundle = null;

    protected ?string $agentGroup = null;

    protected int $maxAgents = 10000;

    protected bool $collectFim = true;

    protected bool $collectRootcheck = true;

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::Wazuh;
    }

    public function collect(EvidenceSource $source): iterable
    {
        $this->connect($source);

        $agents = $this->agents();

        if ($agents === []) {
            yield new NormalisedEvidence(
                externalId: 'wazuh:inventory',
                evidenceType: self::EVIDENCE_TYPE,
                status: ControlStatus::Unknown,
                collectedAt: CarbonImmutable::now()->utc(),
                payload: [
                    'source' => 'wazuh',
                    'reason' => 'no_agents',
                    'agentCount' => 0,
                    'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
                ],
                controlIdentifier: $this->controlIdentifier($source),
            );

            return;
        }

        $fimAvailable = $this->collectFim;
        $rootcheckAvailable = $this->collectRootcheck;

        foreach ($agents as $agent) {
            $agentId = $this->string($agent['id'] ?? null);

            if ($agentId === null) {
                continue;
            }

            try {
                $payload = $this->get('/sca/'.rawurlencode($agentId));
                $policies = $payload['data']['affected_items'] ?? null;

                if (! is_array($policies) || $policies === []) {
                    yield $this->unknown($source, $agent, 'no_sca_policy', null);
                } else {
                    $baseline = $this->evaluateBaseline($agentId, $policies);

                    yield $this->normalise($source, $agent, $policies, $baseline);

                    if (($baseline['family'] ?? null) !== null) {
                        yield $this->normaliseBaseline($source, $agent, $policies, $baseline);
                    }
                }
            } catch (Throwable $exception) {
                yield $this->unknown($source, $agent, 'sca_unavailable', $exception->getMessage());
            }

            if ($fimAvailable) {
                try {
                    $lastScan = $this->get('/syscheck/'.rawurlencode($agentId).'/last_scan');
                    yield $this->normaliseFim($source, $agent, $lastScan);
                } catch (Throwable $exception) {
                    if ($this->isCapabilityUnavailable($exception)) {
                        $fimAvailable = false;
                    } else {
                        yield $this->unknownScan(
                            $source,
                            $agent,
                            self::FIM_EVIDENCE_TYPE,
                            'wazuh:fim:'.$agentId,
                            'fim_unavailable',
                            $exception->getMessage(),
                            fixedTime: false,
                        );
                    }
                }
            }

            if ($rootcheckAvailable) {
                try {
                    $lastScan = $this->get('/rootcheck/'.rawurlencode($agentId).'/last_scan');
                    $counts = $this->get('/rootcheck/'.rawurlencode($agentId), [
                        'limit' => 1,
                        'status' => 'outstanding',
                    ]);
                    yield $this->normaliseRootcheck($source, $agent, $lastScan, $counts);
                } catch (Throwable $exception) {
                    if ($this->isCapabilityUnavailable($exception)) {
                        $rootcheckAvailable = false;
                    } else {
                        yield $this->unknownScan(
                            $source,
                            $agent,
                            self::ROOTCHECK_EVIDENCE_TYPE,
                            'wazuh:rootcheck:'.$agentId,
                            'rootcheck_unavailable',
                            $exception->getMessage(),
                            fixedTime: false,
                        );
                    }
                }
            }
        }
    }

    protected function connect(EvidenceSource $source): void
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $this->baseUrl = $this->baseUrl($configuration);
        $this->username = $this->string($configuration['username'] ?? null);
        $this->password = $this->string($configuration['password'] ?? null);
        $this->timeout = $this->timeout($configuration);
        $this->caBundle = $this->caBundle($configuration);
        $this->agentGroup = $this->string($configuration['agent_group'] ?? null);
        $this->maxAgents = $this->maxAgents($configuration);
        $this->collectFim = $this->boolean($configuration['collect_fim'] ?? null, true);
        $this->collectRootcheck = $this->boolean($configuration['collect_rootcheck'] ?? null, true);

        if ($this->username === null || $this->password === null) {
            throw new InvalidArgumentException('The Wazuh source needs an API username and password.');
        }

        $this->reauthenticate();
    }

    /**
     * Mint the short-lived token. This is the only permitted POST (ADR 0017).
     */
    protected function reauthenticate(): void
    {
        if ($this->baseUrl === null || $this->username === null || $this->password === null) {
            throw new InvalidArgumentException('The Wazuh client is not configured.');
        }

        $response = Http::grcAuthenticate($this->baseUrl, self::AUTHENTICATION_PATH, $this->caBundle)
            ->withBasicAuth($this->username, $this->password)
            ->timeout($this->timeout)
            ->connectTimeout(5)
            ->post(self::AUTHENTICATION_PATH);

        $response->throw();

        $payload = $response->json();
        $token = is_array($payload) ? ($payload['data']['token'] ?? null) : null;

        if (! is_string($token) || $token === '') {
            throw new InvalidArgumentException('Wazuh did not return an authentication token.');
        }

        $this->token = $token;
    }

    protected function read(): PendingRequest
    {
        return Http::grcReadOnly((string) $this->baseUrl, $this->token, [], $this->caBundle)
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    protected function baseUrl(array $configuration): string
    {
        $baseUrl = $configuration['base_url'] ?? null;

        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The Wazuh source needs a valid API base URL.');
        }

        if (! in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('The Wazuh base URL must use http or https.');
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function agents(): array
    {
        $agents = [];
        $total = null;
        $exhausted = true;
        $capped = false;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $params = [
                'limit' => self::PAGE_SIZE,
                'offset' => $page * self::PAGE_SIZE,
            ];

            if ($this->agentGroup !== null) {
                $params['group'] = $this->agentGroup;
            }

            $payload = $this->get('/agents', $params);

            $items = $payload['data']['affected_items'] ?? null;

            if (! is_array($items)) {
                throw new InvalidArgumentException('Wazuh returned an invalid agents payload.');
            }

            foreach ($items as $agent) {
                if (is_array($agent)) {
                    $agents[] = $agent;
                }
            }

            if (is_numeric($payload['data']['total_affected_items'] ?? null)) {
                $total = (int) $payload['data']['total_affected_items'];
            }

            if (count($agents) >= $this->maxAgents) {
                $agents = array_slice($agents, 0, $this->maxAgents);
                $capped = true;
                $exhausted = true;

                break;
            }

            if ($items === [] || ($total !== null && count($agents) >= $total)) {
                $exhausted = true;

                break;
            }

            $exhausted = false;
        }

        if (! $capped && $total !== null && count($agents) < $total) {
            throw new RuntimeException(sprintf(
                'Wazuh reports %d agents but the connector read %d. Raise the collection cap before enabling this source.',
                $total,
                count($agents),
            ));
        }

        if (! $exhausted) {
            throw new RuntimeException(
                'Wazuh returned more agents than the connector may page through. Raise the collection cap before enabling this source.'
            );
        }

        return $agents;
    }

    /**
     * @param  array<string, mixed>  $agent
     * @param  array<int, mixed>  $policies
     * @param  array<string, mixed>  $baseline
     */
    protected function normalise(EvidenceSource $source, array $agent, array $policies, array $baseline = []): NormalisedEvidence
    {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;
        $agentActive = $this->string($agent['status'] ?? null) === 'active';

        $pass = 0;
        $fail = 0;
        $invalid = 0;
        $total = 0;
        $score = null;
        $hasFailure = false;
        $hasIncomplete = false;
        $details = [];
        $latestScanEnd = null;
        $latestScanStart = null;

        foreach ($policies as $policy) {
            if (! is_array($policy)) {
                continue;
            }

            $policyPass = $this->intOrNull($policy['pass'] ?? null);
            $policyFail = $this->intOrNull($policy['fail'] ?? null);
            $policyInvalid = $this->intOrNull($policy['invalid'] ?? null);
            $policyTotal = $this->intOrNull($policy['total_checks'] ?? null);
            $policyScore = $this->intOrNull($policy['score'] ?? null);
            $scanStart = $this->date($policy['start_scan'] ?? null);
            $scanEnd = $this->date($policy['end_scan'] ?? null);

            if ($policyFail !== null && $policyFail > 0) {
                $hasFailure = true;
            }

            if ($policyPass === null || $policyFail === null || $policyInvalid === null || $policyTotal === null) {
                $hasIncomplete = true;
            } else {
                $pass += $policyPass;
                $fail += $policyFail;
                $invalid += $policyInvalid;
                $total += $policyTotal;

                if ($policyTotal <= 0 || $policyInvalid > 0 || $policyPass !== $policyTotal) {
                    $hasIncomplete = true;
                }
            }

            if ($policyScore !== null) {
                $score = $score === null ? $policyScore : min($score, $policyScore);
            }

            if ($scanEnd !== null && ($latestScanEnd === null || $scanEnd->greaterThan($latestScanEnd))) {
                $latestScanEnd = $scanEnd;
            }

            if ($scanStart !== null && ($latestScanStart === null || $scanStart->greaterThan($latestScanStart))) {
                $latestScanStart = $scanStart;
            }

            $details[] = [
                'id' => $this->string($policy['policy_id'] ?? null),
                'name' => $this->string($policy['name'] ?? null),
                'description' => $this->string($policy['description'] ?? null),
                'score' => $policyScore,
                'pass' => $policyPass,
                'fail' => $policyFail,
                'invalid' => $policyInvalid,
                'totalChecks' => $policyTotal,
                'scanStartedAt' => $scanStart?->toIso8601ZuluString(),
                'scanEndedAt' => $scanEnd?->toIso8601ZuluString(),
            ];
        }

        $collectedAt = $latestScanEnd
            ?? $latestScanStart
            ?? $this->date($agent['lastKeepAlive'] ?? null)
            ?? CarbonImmutable::now()->utc();

        $status = match (true) {
            ! $agentActive => ControlStatus::Unknown,
            $details === [] => ControlStatus::Unknown,
            $hasFailure => ControlStatus::Failed,
            $hasIncomplete => ControlStatus::Unknown,
            $total > 0 && $pass === $total && $invalid === 0 => ControlStatus::Effective,
            default => ControlStatus::Unknown,
        };

        return new NormalisedEvidence(
            externalId: 'wazuh:sca:'.$agentId,
            evidenceType: self::EVIDENCE_TYPE,
            status: $status,
            collectedAt: $collectedAt,
            payload: [
                'source' => 'wazuh',
                'agent' => $this->agentPayload($agent, $agentName),
                'score' => $score,
                'pass' => $pass,
                'fail' => $fail,
                'invalid' => $invalid,
                'totalChecks' => $total,
                'policyCount' => count($details),
                'policies' => $details,
                'baseline' => $baseline,
                'agentActive' => $agentActive,
                'scanStartedAt' => $latestScanStart?->toIso8601ZuluString(),
                'scanEndedAt' => $latestScanEnd?->toIso8601ZuluString(),
                'scanAgeDays' => $latestScanEnd === null ? null : $this->ageDays($latestScanEnd),
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * Evaluate the tailored SWOCTS SCA baseline from the individual SCA checks.
     *
     * The full CIS benchmark stays in the evidence payload for visibility; this
     * summary records whether the curated baseline titles for the agent's
     * policy family all passed. Missing titles or check API failures keep the
     * baseline unsupported/incomplete, never a pass.
     *
     * @param  array<int, mixed>  $policies
     * @return array<string, mixed>
     */
    protected function evaluateBaseline(string $agentId, array $policies): array
    {
        $config = config('wazuh_sca_baseline', []);
        $config = is_array($config) ? $config : [];
        $profile = $this->string($config['profile'] ?? null) ?? 'swocts-sca-baseline-v1';
        $families = is_array($config['families'] ?? null) ? $config['families'] : [];
        $checksByFamily = is_array($config['checks'] ?? null) ? $config['checks'] : [];

        $matchingPolicies = [];

        foreach ($policies as $policy) {
            if (! is_array($policy)) {
                continue;
            }

            $policyId = $this->string($policy['policy_id'] ?? null);

            if ($policyId === null) {
                continue;
            }

            $family = $families[$policyId] ?? null;

            if (is_string($family) && $family !== '') {
                $matchingPolicies[$policyId] = $family;
            }
        }

        $family = $matchingPolicies === [] ? null : reset($matchingPolicies);
        $required = [];

        if (is_string($family) && is_array($checksByFamily[$family] ?? null)) {
            $required = array_values(array_unique(array_map(
                static fn (mixed $title): string => (string) $title,
                $checksByFamily[$family]
            )));
        }

        $baseline = [
            'profile' => $profile,
            'family' => $family,
            'supported' => false,
            'requiredChecks' => count($required),
            'matchedChecks' => 0,
            'passedChecks' => 0,
            'failedChecks' => 0,
            'missingChecks' => count($required),
            'failedTitles' => [],
            'missingTitles' => [],
            'error' => $family === null ? 'unsupported_policy' : ($required === [] ? 'empty_baseline' : null),
        ];

        if ($family === null || $required === []) {
            return $baseline;
        }

        $wanted = array_fill_keys($required, true);
        $results = [];

        try {
            foreach ($matchingPolicies as $policyId => $_family) {
                $offset = 0;
                $pages = 0;

                while (true) {
                    if ($pages >= self::MAX_PAGES) {
                        throw new RuntimeException('Wazuh returned more SCA checks than the connector may page through.');
                    }

                    $payload = $this->get(
                        '/sca/'.rawurlencode($agentId).'/checks/'.rawurlencode($policyId),
                        ['limit' => self::PAGE_SIZE, 'offset' => $offset]
                    );

                    $items = $payload['data']['affected_items'] ?? null;

                    if (! is_array($items)) {
                        throw new InvalidArgumentException('Wazuh returned an invalid SCA checks payload.');
                    }

                    foreach ($items as $item) {
                        if (! is_array($item)) {
                            continue;
                        }

                        $title = $this->string($item['title'] ?? null);

                        if ($title === null || ! isset($wanted[$title])) {
                            continue;
                        }

                        $result = strtolower((string) ($item['result'] ?? ''));

                        if (! isset($results[$title])) {
                            $results[$title] = true;
                        }

                        if ($result !== 'passed') {
                            $results[$title] = false;
                        }
                    }

                    $total = is_numeric($payload['data']['total_affected_items'] ?? null)
                        ? (int) $payload['data']['total_affected_items']
                        : null;
                    $offset += count($items);
                    $pages++;

                    if ($items === [] || ($total !== null && $offset >= $total)) {
                        break;
                    }
                }
            }
        } catch (Throwable $exception) {
            $baseline['error'] = mb_substr($exception->getMessage(), 0, 160);

            return $baseline;
        }

        $missing = [];
        $failed = [];
        $passed = 0;

        foreach ($required as $title) {
            if (! array_key_exists($title, $results)) {
                $missing[] = $title;
            } elseif ($results[$title] === true) {
                $passed++;
            } else {
                $failed[] = $title;
            }
        }

        $baseline['supported'] = true;
        $baseline['matchedChecks'] = count($required) - count($missing);
        $baseline['passedChecks'] = $passed;
        $baseline['failedChecks'] = count($failed);
        $baseline['missingChecks'] = count($missing);
        $baseline['failedTitles'] = array_slice($failed, 0, 25);
        $baseline['missingTitles'] = array_slice($missing, 0, 25);

        return $baseline;
    }

    /**
     * Emit the tailored SCA baseline evidence for an agent with a mapped policy.
     *
     * @param  array<string, mixed>  $agent
     * @param  array<int, mixed>  $policies
     * @param  array<string, mixed>  $baseline
     */
    protected function normaliseBaseline(
        EvidenceSource $source,
        array $agent,
        array $policies,
        array $baseline,
    ): NormalisedEvidence {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;
        $agentActive = $this->string($agent['status'] ?? null) === 'active';
        $latestScanEnd = null;
        $latestScanStart = null;

        foreach ($policies as $policy) {
            if (! is_array($policy)) {
                continue;
            }

            $scanEnd = $this->date($policy['end_scan'] ?? null);
            $scanStart = $this->date($policy['start_scan'] ?? null);

            if ($scanEnd !== null && ($latestScanEnd === null || $scanEnd->greaterThan($latestScanEnd))) {
                $latestScanEnd = $scanEnd;
            }

            if ($scanStart !== null && ($latestScanStart === null || $scanStart->greaterThan($latestScanStart))) {
                $latestScanStart = $scanStart;
            }
        }

        $scanAgeDays = $latestScanEnd === null ? null : $this->ageDays($latestScanEnd);
        $supported = (bool) ($baseline['supported'] ?? false);
        $failed = (int) ($baseline['failedChecks'] ?? 0);
        $missing = (int) ($baseline['missingChecks'] ?? 0);

        $status = match (true) {
            ! $agentActive => ControlStatus::Unknown,
            ! $supported => ControlStatus::Unknown,
            $scanAgeDays === null || $scanAgeDays > 7 => ControlStatus::Unknown,
            $failed > 0 || $missing > 0 => ControlStatus::Failed,
            default => ControlStatus::Effective,
        };

        return new NormalisedEvidence(
            externalId: 'wazuh:sca:'.$agentId,
            evidenceType: self::BASELINE_EVIDENCE_TYPE,
            status: $status,
            collectedAt: CarbonImmutable::now()->utc(),
            payload: [
                'source' => 'wazuh',
                'capability' => 'sca_baseline',
                'agent' => $this->agentPayload($agent, $agentName),
                'agentActive' => $agentActive,
                'baseline' => $baseline,
                'scanStartedAt' => $latestScanStart?->toIso8601ZuluString(),
                'scanEndedAt' => $latestScanEnd?->toIso8601ZuluString(),
                'scaScanAgeDays' => $scanAgeDays,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $agent
     * @param  array<string, mixed>  $payload
     */
    protected function normaliseFim(EvidenceSource $source, array $agent, array $payload): NormalisedEvidence
    {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;
        $agentActive = $this->string($agent['status'] ?? null) === 'active';
        $scan = $this->scanDates($payload);
        $endedAt = $scan['end'] ?? $scan['start'] ?? null;

        if ($scan === null || $endedAt === null) {
            return $this->unknownScan(
                $source,
                $agent,
                self::FIM_EVIDENCE_TYPE,
                'wazuh:fim:'.$agentId,
                'no_fim_scan',
                null,
                fixedTime: true,
            );
        }

        $scanAgeDays = $this->ageDays($endedAt);
        $scanFresh = $scanAgeDays <= self::FIM_STALE_DAYS;
        $status = match (true) {
            ! $agentActive => ControlStatus::Unknown,
            ! $scanFresh => ControlStatus::Unknown,
            default => ControlStatus::Effective,
        };

        return new NormalisedEvidence(
            externalId: 'wazuh:fim:'.$agentId,
            evidenceType: self::FIM_EVIDENCE_TYPE,
            status: $status,
            collectedAt: $endedAt,
            payload: [
                'source' => 'wazuh',
                'capability' => 'fim',
                'agent' => $this->agentPayload($agent, $agentName),
                'agentActive' => $agentActive,
                'scanStartedAt' => $scan['start']?->toIso8601ZuluString(),
                'scanEndedAt' => $endedAt->toIso8601ZuluString(),
                'scanAgeDays' => $scanAgeDays,
                'scanFresh' => $scanFresh,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $agent
     * @param  array<string, mixed>  $lastScanPayload
     * @param  array<string, mixed>  $countsPayload
     */
    protected function normaliseRootcheck(
        EvidenceSource $source,
        array $agent,
        array $lastScanPayload,
        array $countsPayload,
    ): NormalisedEvidence {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;
        $agentActive = $this->string($agent['status'] ?? null) === 'active';
        $scan = $this->scanDates($lastScanPayload);
        $endedAt = $scan['end'] ?? $scan['start'] ?? null;

        if ($scan === null || $endedAt === null) {
            return $this->unknownScan(
                $source,
                $agent,
                self::ROOTCHECK_EVIDENCE_TYPE,
                'wazuh:rootcheck:'.$agentId,
                'no_rootcheck_scan',
                null,
                fixedTime: true,
            );
        }

        $outstanding = $this->intOrNull($countsPayload['data']['total_affected_items'] ?? null);

        if ($outstanding === null) {
            return $this->unknownScan(
                $source,
                $agent,
                self::ROOTCHECK_EVIDENCE_TYPE,
                'wazuh:rootcheck:'.$agentId,
                'rootcheck_counts_unavailable',
                'Wazuh did not return a rootcheck result count.',
                fixedTime: false,
            );
        }

        $scanAgeDays = $this->ageDays($endedAt);
        $scanFresh = $scanAgeDays <= self::ROOTCHECK_STALE_DAYS;
        $status = match (true) {
            ! $agentActive => ControlStatus::Unknown,
            ! $scanFresh => ControlStatus::Unknown,
            $outstanding > 0 => ControlStatus::Failed,
            default => ControlStatus::Effective,
        };

        return new NormalisedEvidence(
            externalId: 'wazuh:rootcheck:'.$agentId,
            evidenceType: self::ROOTCHECK_EVIDENCE_TYPE,
            status: $status,
            collectedAt: $endedAt,
            payload: [
                'source' => 'wazuh',
                'capability' => 'rootcheck',
                'agent' => $this->agentPayload($agent, $agentName),
                'agentActive' => $agentActive,
                'scanStartedAt' => $scan['start']?->toIso8601ZuluString(),
                'scanEndedAt' => $endedAt->toIso8601ZuluString(),
                'scanAgeDays' => $scanAgeDays,
                'scanFresh' => $scanFresh,
                'outstanding' => $outstanding,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{start: ?CarbonImmutable, end: ?CarbonImmutable}|null
     */
    protected function scanDates(array $payload): ?array
    {
        $items = $payload['data']['affected_items'] ?? null;

        if (! is_array($items) || $items === []) {
            return null;
        }

        $item = $items[0] ?? null;

        if (! is_array($item)) {
            return null;
        }

        $start = $this->date($item['start'] ?? null);
        $end = $this->date($item['end'] ?? null);

        if ($start === null && $end === null) {
            return null;
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * @param  array<string, mixed>  $agent
     */
    protected function unknownScan(
        EvidenceSource $source,
        array $agent,
        string $evidenceType,
        string $externalId,
        string $reason,
        ?string $error,
        bool $fixedTime,
    ): NormalisedEvidence {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;
        $anchor = $fixedTime
            ? ($this->date($agent['dateAdd'] ?? null))
            : ($this->date($agent['lastKeepAlive'] ?? null));
        $collectedAt = $anchor ?? CarbonImmutable::now()->utc();

        return new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: $evidenceType,
            status: ControlStatus::Unknown,
            collectedAt: $collectedAt,
            payload: [
                'source' => 'wazuh',
                'capability' => $evidenceType === self::FIM_EVIDENCE_TYPE ? 'fim' : 'rootcheck',
                'agent' => $this->agentPayload($agent, $agentName),
                'agentActive' => $this->string($agent['status'] ?? null) === 'active',
                'reason' => $reason,
                'error' => $error,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    protected function isCapabilityUnavailable(Throwable $exception): bool
    {
        return $exception instanceof RequestException
            && in_array($exception->response->status(), [403, 404], true);
    }

    /**
     * @param  array<string, mixed>  $agent
     */
    protected function unknown(
        EvidenceSource $source,
        array $agent,
        string $reason,
        ?string $error,
    ): NormalisedEvidence {
        $agentId = $this->string($agent['id'] ?? null) ?? 'unknown';
        $agentName = $this->string($agent['name'] ?? null) ?? $agentId;

        // A missing policy is a configuration gap; keep one record rather than
        // writing a new one on every run. An outage is timestamped by the last
        // contact so repeated failures remain visible as history.
        $collectedAt = $reason === 'no_sca_policy'
            ? ($this->date($agent['dateAdd'] ?? null) ?? CarbonImmutable::now()->utc())
            : ($this->date($agent['lastKeepAlive'] ?? null) ?? CarbonImmutable::now()->utc());

        return new NormalisedEvidence(
            externalId: 'wazuh:sca:'.$agentId,
            evidenceType: self::EVIDENCE_TYPE,
            status: ControlStatus::Unknown,
            collectedAt: $collectedAt,
            payload: [
                'source' => 'wazuh',
                'agent' => $this->agentPayload($agent, $agentName),
                'agentActive' => $this->string($agent['status'] ?? null) === 'active',
                'reason' => $reason,
                'error' => $error,
                'capturedAt' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            ],
            assetIdentifier: $agentName,
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * @param  array<string, mixed>  $agent
     * @return array<string, mixed>
     */
    protected function agentPayload(array $agent, string $agentName): array
    {
        return [
            'id' => $this->string($agent['id'] ?? null),
            'name' => $agentName,
            'status' => $this->string($agent['status'] ?? null),
            'version' => $this->string($agent['version'] ?? null),
            'ip' => $this->string($agent['ip'] ?? null),
            'os' => $this->os($agent['os'] ?? null),
            'groups' => $this->groups($agent['group'] ?? null),
            'lastKeepAlive' => $this->string($agent['lastKeepAlive'] ?? null),
        ];
    }

    /**
     * @return array<string, string|null>|null
     */
    protected function os(mixed $os): ?array
    {
        if (! is_array($os)) {
            return null;
        }

        return [
            'name' => $this->string($os['name'] ?? null),
            'version' => $this->string($os['version'] ?? null),
            'platform' => $this->string($os['platform'] ?? null),
            'arch' => $this->string($os['arch'] ?? null),
        ];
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
            $name = is_array($group) ? $this->string($group['name'] ?? null) : $this->string($group);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function get(string $path, array $query = []): array
    {
        $response = $this->read()->get($path, $query);

        // A JWT lasts 900 seconds. A large fleet can outlive it; mint a new one
        // and retry rather than turning the rest of the run into Unknown.
        if ($response->status() === 401) {
            $this->reauthenticate();
            $response = $this->read()->get($path, $query);
        }

        $response->throw();

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new InvalidArgumentException("Wazuh returned a non-object payload for {$path}.");
        }

        if (isset($payload['error']) && (int) $payload['error'] !== 0) {
            $message = is_string($payload['message'] ?? null) ? $payload['message'] : 'unknown error';

            throw new RuntimeException("Wazuh API error for {$path}: {$message}");
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    protected function caBundle(array $configuration): ?string
    {
        $path = $configuration['ca_bundle'] ?? null;

        if ($path === null || $path === '') {
            return null;
        }

        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(
                'The Wazuh CA bundle must be a readable PEM file on the OpenGRC host.'
            );
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    protected function timeout(array $configuration): int
    {
        $timeout = $configuration['timeout'] ?? 15;

        return is_numeric($timeout) ? max(1, min(120, (int) $timeout)) : 15;
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    protected function maxAgents(array $configuration): int
    {
        $max = $configuration['max_agents'] ?? 10000;

        return is_numeric($max) ? max(1, min(50000, (int) $max)) : 10000;
    }

    protected function controlIdentifier(EvidenceSource $source): ?string
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $identifier = $configuration['control_identifier'] ?? null;

        return is_string($identifier) && trim($identifier) !== '' ? trim($identifier) : null;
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

    protected function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    protected function boolean(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    protected function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
