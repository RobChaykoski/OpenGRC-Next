<?php

namespace App\Console\Commands;

use App\Models\EndpointPolicyBundle;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use JsonException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:agent:policy:publish')]
class PublishEndpointPolicy extends Command
{
    protected $signature = 'opengrc:agent:policy:publish
                            {file : Path to the endpoint policy payload JSON}
                            {--private-key= : Path to the base64 Ed25519 private seed (or 64-byte secret key)}
                            {--policy-version= : Override the policy version from the JSON payload}';

    protected $description = 'Validate, sign and publish an endpoint policy bundle for agents';

    public function handle(): int
    {
        if (! function_exists('sodium_crypto_sign_detached')) {
            $this->error('The PHP sodium extension is required.');

            return self::FAILURE;
        }

        $file = (string) $this->argument('file');
        $keyPath = trim((string) $this->option('private-key'));

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("Policy payload file is not readable: {$file}");

            return self::FAILURE;
        }
        if ($keyPath === '' || ! is_file($keyPath) || ! is_readable($keyPath)) {
            $this->error('Pass --private-key pointing to the protected Ed25519 seed file.');

            return self::FAILURE;
        }

        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($keyPath) & 0077) !== 0) {
            $this->error('Private key file must not be readable by group or others (chmod 600).');

            return self::FAILURE;
        }

        try {
            $payload = (string) file_get_contents($file);
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('Policy payload is not valid JSON: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! is_array($decoded)) {
            $this->error('Policy payload must be a JSON object.');

            return self::FAILURE;
        }

        $version = trim((string) ($this->option('policy-version') ?: ($decoded['version'] ?? '')));
        if ($version === '') {
            $this->error('Policy payload needs a non-empty version or --version.');

            return self::FAILURE;
        }

        $problem = $this->validatePolicy($decoded);
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $secretKey = $this->readSecretKey($keyPath);
        if ($secretKey === null) {
            $this->error('Private key must be base64 of a 32-byte Ed25519 seed or a 64-byte secret key.');

            return self::FAILURE;
        }

        if (EndpointPolicyBundle::query()->where('version', $version)->exists()) {
            $this->error("Policy version [{$version}] already exists. Publish a new version.");

            return self::FAILURE;
        }

        $signature = sodium_crypto_sign_detached($payload, $secretKey);
        $sha256 = hash('sha256', $payload);
        $publicKey = sodium_crypto_sign_publickey_from_secretkey($secretKey);

        $bundle = EndpointPolicyBundle::create([
            'version' => $version,
            'payload_sha256' => $sha256,
            'envelope' => [
                'schema' => 'opengrc.policy-bundle/v1',
                'payload' => base64_encode($payload),
                'signature' => base64_encode($signature),
            ],
            'published_at' => Carbon::now(),
        ]);

        $this->info('Endpoint policy published.');
        $this->line('Version: '.$bundle->version);
        $this->line('Payload SHA-256: '.$bundle->payload_sha256);
        $this->line('Signing public key (base64): '.base64_encode($publicKey));
        $this->line('Agents with this public key in policy_public_key will apply it.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function validatePolicy(array $policy): ?string
    {
        if (! isset($policy['checks']) || ! is_array($policy['checks']) || $policy['checks'] === []) {
            return 'Policy must define at least one check.';
        }

        $seen = [];
        foreach ($policy['checks'] as $index => $check) {
            if (! is_array($check)) {
                return "Check {$index} must be an object.";
            }
            $id = trim((string) ($check['id'] ?? ''));
            $type = trim((string) ($check['type'] ?? ''));
            if ($id === '' || $type === '') {
                return "Check {$index} needs id and type.";
            }
            if (isset($seen[$id])) {
                return "Duplicate check id [{$id}].";
            }
            $seen[$id] = true;

            $name = trim((string) ($check['name'] ?? ''));
            $value = trim((string) ($check['value'] ?? ''));
            switch ($type) {
                case 'software_required':
                case 'software_forbidden':
                    if ($name === '') {
                        return "Check [{$id}] requires a software name.";
                    }
                    break;
                case 'os_version_min':
                    if ($value === '') {
                        return "Check [{$id}] requires a minimum OS version value.";
                    }
                    break;
                default:
                    return "Check [{$id}] has unsupported type [{$type}].";
            }
        }

        return null;
    }

    private function readSecretKey(string $path): ?string
    {
        $raw = trim((string) file_get_contents($path));
        $decoded = base64_decode($raw, true);
        if ($decoded === false) {
            $decoded = $raw;
        }

        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($decoded));
        }
        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return $decoded;
        }

        return null;
    }
}
