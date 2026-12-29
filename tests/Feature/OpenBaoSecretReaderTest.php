<?php

namespace Tests\Feature;

use App\Services\Secrets\OpenBaoSecretReader;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class OpenBaoSecretReaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
    public function it_reads_kv_v2_data_with_the_connector_secrets_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/wazuh-api' => Http::response([
                'data' => [
                    'data' => [
                        'username' => 'opengrc',
                        'password' => 'runtime-password',
                    ],
                    'metadata' => ['version' => 3],
                ],
            ]),
        ]);

        $values = app(OpenBaoSecretReader::class)->read('openbao://secret/opengrc/wazuh-api');

        $this->assertSame([
            'username' => 'opengrc',
            'password' => 'runtime-password',
        ], $values);

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && $request->url() === 'https://bao.test/v1/secret/data/opengrc/wazuh-api'
            && $request->hasHeader('X-Vault-Token', 'connector-secrets-token'));
        Http::assertNotSent(fn ($request): bool => $request->hasHeader('X-Vault-Token', 'metadata-token'));
    }

    #[Test]
    public function a_reference_outside_the_allowed_prefix_is_rejected_without_a_request(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $reader = app(OpenBaoSecretReader::class);

        foreach ([
            'openbao://secret/other/wazuh-api',
            'openbao://secret/opengrc/../other/secret',
            'openbao://secret/opengrc',
            'vault://secret/opengrc/wazuh-api',
        ] as $reference) {
            try {
                $reader->read($reference);
                $this->fail("Expected {$reference} to be rejected.");
            } catch (RuntimeException $exception) {
                $this->assertStringNotContainsString('runtime-password', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function a_missing_secrets_token_is_rejected(): void
    {
        config(['services.openbao.secrets_token' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENBAO_SECRETS_TOKEN');

        app(OpenBaoSecretReader::class)->read('openbao://secret/opengrc/wazuh-api');
    }

    #[Test]
    public function a_non_successful_response_reports_the_status_without_the_body(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bao.test/v1/secret/data/opengrc/wazuh-api' => Http::response(
                ['errors' => ['permission denied', 'leaked-body-value']],
                403
            ),
        ]);

        try {
            app(OpenBaoSecretReader::class)->read('openbao://secret/opengrc/wazuh-api');
            $this->fail('Expected the 403 response to throw.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 403', $exception->getMessage());
            $this->assertStringNotContainsString('leaked-body-value', $exception->getMessage());
        }
    }
}
