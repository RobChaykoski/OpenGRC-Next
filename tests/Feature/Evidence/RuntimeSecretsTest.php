<?php

namespace Tests\Feature\Evidence;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Evidence\CollectionRunner;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\SourceConfigurationResolver;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class RuntimeSecretsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RuntimeSecretConnector::$seenConfiguration = null;

        app(ConnectorRegistry::class)->register(
            EvidenceSourceType::Patchmon,
            RuntimeSecretConnector::class
        );
    }

    protected function openBao(): void
    {
        config([
            'services.openbao' => [
                'base_url' => 'https://bao.test',
                'token' => 'metadata-token',
                'secrets_token' => 'connector-secrets-token',
                'kv_mount' => 'secret',
                'timeout' => 5,
            ],
        ]);
    }

    #[Test]
    public function the_resolver_overlays_secrets_without_mutating_or_persisting_them(): void
    {
        $this->openBao();
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/patchmon-api' => Http::response([
                'data' => [
                    'data' => [
                        'base_url' => 'https://patchmon.from-openbao.test/api',
                        'username' => 'opengrc',
                        'password' => 'runtime-password',
                        'collect_patch_policies' => true,
                    ],
                ],
            ]),
        ]);

        $source = EvidenceSource::create([
            'name' => 'PatchMon OpenBao',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'secret_reference' => 'openbao://secret/opengrc/patchmon-api',
            'configuration' => [
                'base_url' => 'https://patchmon.stored.test/api',
                'username' => 'stored-user',
                'password' => 'stored-password',
            ],
        ]);

        $resolved = app(SourceConfigurationResolver::class)->resolve($source);

        $this->assertSame('https://patchmon.from-openbao.test/api', $resolved->configuration['base_url']);
        $this->assertSame('opengrc', $resolved->configuration['username']);
        $this->assertSame('runtime-password', $resolved->configuration['password']);
        $this->assertArrayNotHasKey('collect_patch_policies', $resolved->configuration);

        $this->assertArrayNotHasKey('password', $source->configuration);
        $this->assertArrayNotHasKey('password', $source->fresh()?->configuration ?? []);
        $this->assertArrayNotHasKey('token', $source->fresh()?->configuration ?? []);

        $raw = (string) DB::table('evidence_sources')->where('id', $source->getKey())->value('configuration');
        $this->assertStringNotContainsString('runtime-password', $raw);
        $this->assertStringNotContainsString('stored-password', $raw);
    }

    #[Test]
    public function saving_a_source_with_a_reference_strips_stored_credentials(): void
    {
        $source = EvidenceSource::create([
            'name' => 'Wazuh OpenBao',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'secret_reference' => 'openbao://secret/opengrc/wazuh-api',
            'configuration' => [
                'base_url' => 'https://wazuh.test:55000',
                'username' => 'opengrc',
                'password' => 'stored-password',
                'token' => 'stored-token',
                'patching_password' => 'stored-policy-password',
                'key' => 'stored-key',
                'secret' => 'stored-secret',
                'collect_fim' => true,
            ],
        ]);

        $configuration = $source->fresh()?->configuration ?? [];

        $this->assertSame('https://wazuh.test:55000', $configuration['base_url']);
        $this->assertSame('opengrc', $configuration['username']);
        $this->assertTrue($configuration['collect_fim']);
        $this->assertArrayNotHasKey('password', $configuration);
        $this->assertArrayNotHasKey('token', $configuration);
        $this->assertArrayNotHasKey('patching_password', $configuration);
        $this->assertArrayNotHasKey('key', $configuration);
        $this->assertArrayNotHasKey('secret', $configuration);
    }

    #[Test]
    public function a_source_without_a_reference_keeps_its_stored_configuration(): void
    {
        $source = EvidenceSource::create([
            'name' => 'Stored config',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://patchmon.test', 'password' => 'stored-password'],
        ]);

        $resolved = app(SourceConfigurationResolver::class)->resolve($source);

        $this->assertSame($source, $resolved);
        $this->assertSame('stored-password', $resolved->configuration['password']);
    }

    #[Test]
    public function collection_uses_runtime_credentials_and_never_persists_them(): void
    {
        $this->openBao();
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/patchmon-api' => Http::response([
                'data' => ['data' => [
                    'base_url' => 'https://patchmon.test/api',
                    'username' => 'opengrc',
                    'password' => 'runtime-password',
                ]],
            ]),
        ]);

        $source = $this->source();

        $job = app(CollectionRunner::class)->run($source);

        $this->assertSame(EvidenceJobStatus::Completed, $job->status);
        $this->assertSame('runtime-password', RuntimeSecretConnector::$seenConfiguration['password'] ?? null);
        $this->assertSame('https://patchmon.test/api', RuntimeSecretConnector::$seenConfiguration['base_url'] ?? null);
        $this->assertArrayNotHasKey('password', $source->fresh()?->configuration ?? []);

        $raw = (string) DB::table('evidence_sources')->where('id', $source->getKey())->value('configuration');
        $this->assertStringNotContainsString('runtime-password', $raw);
    }

    #[Test]
    public function a_failed_openbao_read_fails_the_job_visibly_without_leaking_values(): void
    {
        $this->openBao();
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/patchmon-api' => Http::response(
                ['errors' => ['permission denied']],
                403
            ),
        ]);

        $source = $this->source();

        $job = app(CollectionRunner::class)->run($source);

        $this->assertSame(EvidenceJobStatus::Failed, $job->status);
        $this->assertStringContainsString('HTTP 403', (string) $job->error);
        $this->assertNull(RuntimeSecretConnector::$seenConfiguration);
        $this->assertNull($source->fresh()?->last_run_at);
    }

    #[Test]
    public function a_secret_without_a_recognised_credential_field_is_rejected(): void
    {
        $this->openBao();
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/patchmon-api' => Http::response([
                'data' => ['data' => ['unrelated' => 'value', 'collect_patch_policies' => 'true']],
            ]),
        ]);

        $source = $this->source();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not contain a recognised credential field');

        app(SourceConfigurationResolver::class)->resolve($source);
    }

    protected function source(): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'PatchMon runtime',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'secret_reference' => 'openbao://secret/opengrc/patchmon-api',
            'configuration' => ['base_url' => 'https://patchmon.test/api'],
        ]);
    }
}

final class RuntimeSecretConnector implements EvidenceConnector
{
    /** @var array<string, mixed>|null */
    public static ?array $seenConfiguration = null;

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::Patchmon;
    }

    public function collect(EvidenceSource $source): iterable
    {
        self::$seenConfiguration = $source->configuration;

        yield new NormalisedEvidence(
            externalId: 'patchmon:runtime',
            evidenceType: 'patch-compliance',
            status: ControlStatus::Effective,
            collectedAt: CarbonImmutable::parse('2026-12-29T00:00:00Z'),
            payload: ['securityUpdates' => 0],
        );
    }
}
