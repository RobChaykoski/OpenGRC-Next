<?php

namespace App\Services\Network;

/**
 * Add the current drift fact to a network evidence payload before a rule runs.
 *
 * The baseline lives in OpenGRC, not on the device, so it cannot be a fact the
 * collector sends. Only a rule that declares `baseline: true` is enriched, and
 * a device with no approved baseline is left without `config.drift` so the check
 * is Unknown rather than a pass.
 */
final class NetworkBaselineEnricher
{
    public function __construct(private readonly NetworkConfigBaselineService $baselines) {}

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function enrich(array $definition, array $payload, string $externalId): array
    {
        if (data_get($definition, 'baseline') !== true) {
            return $payload;
        }

        $hash = data_get($payload, 'config.hash');

        if (! is_string($hash) || trim($hash) === '') {
            return $payload;
        }

        $baseline = $this->baselines->forExternalId($externalId);

        if ($baseline === null) {
            return $payload;
        }

        $payload['config']['drift'] = $this->baselines->drift($hash, $baseline);
        $payload['config']['baselineApprovedAt'] = $baseline->approved_at?->toIso8601ZuluString();
        $payload['config']['baselineHash'] = $baseline->config_hash;

        return $payload;
    }
}
