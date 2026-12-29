<?php

namespace App\Services\Evidence;

use App\Models\EvidenceSource;
use App\Services\Secrets\OpenBaoSecretReader;
use InvalidArgumentException;
use RuntimeException;

/**
 * Overlay runtime credentials from OpenBao onto an evidence source.
 *
 * The source row keeps non-secret settings and a secret_reference; secret
 * values live in OpenBao and are fetched when collection runs. The resolved
 * copy is in memory only and is never saved back. Sources without a reference
 * are returned unchanged so existing encrypted configurations keep working.
 */
class SourceConfigurationResolver
{
    /**
     * Configuration keys an OpenBao secret may supply. Anything else in the
     * secret payload is ignored so a secret cannot change collection policy.
     */
    public const SECRET_KEYS = [
        'base_url',
        'username',
        'password',
        'patching_username',
        'patching_password',
        'token',
        'key',
        'secret',
    ];

    public function __construct(protected OpenBaoSecretReader $reader) {}

    public function resolve(EvidenceSource $source): EvidenceSource
    {
        $reference = $source->secret_reference;

        if (! is_string($reference) || trim($reference) === '') {
            return $source;
        }

        $reference = trim($reference);

        if (! str_starts_with($reference, 'openbao://')) {
            throw new InvalidArgumentException(
                'The evidence source secret reference must use the openbao:// scheme.'
            );
        }

        $secret = $this->reader->read($reference);
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $supplied = 0;

        foreach (self::SECRET_KEYS as $key) {
            $value = $secret[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $configuration[$key] = $value;
                $supplied++;
            }
        }

        if ($supplied === 0) {
            throw new RuntimeException(
                "The OpenBao secret {$reference} did not contain a recognised credential field."
            );
        }

        $resolved = clone $source;
        $resolved->configuration = $configuration;

        return $resolved;
    }
}
