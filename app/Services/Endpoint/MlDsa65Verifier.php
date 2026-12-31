<?php

namespace App\Services\Endpoint;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Verify FIPS 204 ML-DSA-65 signatures.
 *
 * PHP's OpenSSL binding is used when the linked OpenSSL supports ML-DSA (3.5+).
 * Production images built on OpenSSL 3.0 use the stdlib-only Go helper built
 * from agent/cmd/opengrc-pqverify. Any unavailable/failed verification path
 * fails closed.
 */
class MlDsa65Verifier
{
    private const PUBLIC_KEY_BYTES = 1952;

    private const SIGNATURE_BYTES = 3309;

    public function verify(string $publicKeyBase64, string $message, string $signatureBase64): bool
    {
        $publicKey = base64_decode(trim($publicKeyBase64), true);
        $signature = base64_decode(trim($signatureBase64), true);

        if ($publicKey === false || $signature === false) {
            return false;
        }
        if (strlen($publicKey) !== self::PUBLIC_KEY_BYTES || strlen($signature) !== self::SIGNATURE_BYTES) {
            return false;
        }

        $native = $this->verifyNative($publicKey, $message, $signature);
        if ($native !== null) {
            return $native;
        }

        return $this->verifyWithHelper($publicKey, $message, $signature);
    }

    private function verifyNative(string $publicKey, string $message, string $signature): ?bool
    {
        if (! function_exists('openssl_pkey_get_public') || ! function_exists('openssl_verify')) {
            return null;
        }

        $pem = $this->publicKeyPem($publicKey);
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }

        $result = @openssl_verify($message, $signature, $key, 0);
        if ($result === 1) {
            return true;
        }
        if ($result === 0) {
            return false;
        }

        return null;
    }

    private function publicKeyPem(string $publicKey): string
    {
        // SubjectPublicKeyInfo for id-ml-dsa-65 (2.16.840.1.101.3.4.3.18).
        $oid = hex2bin('608648016503040312');
        $algId = $this->derTag(0x30, $this->derTag(0x06, $oid));
        $bitString = $this->derTag(0x03, "\x00".$publicKey);
        $spki = $this->derTag(0x30, $algId.$bitString);

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($spki), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private function derTag(int $tag, string $value): string
    {
        return chr($tag).$this->derLength(strlen($value)).$value;
    }

    private function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function verifyWithHelper(string $publicKey, string $message, string $signature): bool
    {
        $binary = (string) config('endpoint_agent.pq_verify_binary', '/usr/local/bin/opengrc-pqverify');
        if ($binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            return false;
        }

        $payload = json_encode([
            'public_key' => base64_encode($publicKey),
            'message' => base64_encode($message),
            'signature' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            return false;
        }

        try {
            $process = new Process([$binary]);
            $process->setInput($payload);
            $process->setTimeout(5);
            $process->run();
            if (! $process->isSuccessful()) {
                return false;
            }
            $decoded = json_decode(trim($process->getOutput()), true);

            return is_array($decoded) && ($decoded['valid'] ?? false) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
