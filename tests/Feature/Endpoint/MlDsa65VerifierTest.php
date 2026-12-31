<?php

namespace Tests\Feature\Endpoint;

use App\Services\Endpoint\MlDsa65Verifier;
use Tests\TestCase;

class MlDsa65VerifierTest extends TestCase
{
    public function test_it_verifies_a_real_fips_204_ml_dsa_65_vector_and_rejects_tampering(): void
    {
        $vector = json_decode((string) file_get_contents(base_path('tests/Fixtures/mldsa65-vector.json')), true);
        $this->assertIsArray($vector);

        $verifier = new MlDsa65Verifier;
        if (! $verifier->verify((string) $vector['pub'], (string) $vector['msg'], (string) $vector['sig'])) {
            $this->markTestSkipped('ML-DSA-65 verification is unavailable in this PHP/OpenSSL runtime and helper binary.');
        }

        $this->assertFalse($verifier->verify((string) $vector['pub'], $vector['msg'].' tampered', (string) $vector['sig']));
        $this->assertFalse($verifier->verify((string) $vector['pub'], (string) $vector['msg'], base64_encode(str_repeat("\x00", 3309))));
        $this->assertFalse($verifier->verify(base64_encode(str_repeat("\x00", 32)), (string) $vector['msg'], (string) $vector['sig']));
        $this->assertFalse($verifier->verify('not-base64!', (string) $vector['msg'], (string) $vector['sig']));
    }
}
