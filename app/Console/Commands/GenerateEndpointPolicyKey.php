<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:agent:policy:keygen')]
class GenerateEndpointPolicyKey extends Command
{
    protected $signature = 'opengrc:agent:policy:keygen
                            {--out= : Write the base64 Ed25519 private seed to this file (mode 600)}
                            {--force : Overwrite an existing key file}';

    protected $description = 'Generate an Ed25519 signing key for endpoint policy bundles';

    public function handle(): int
    {
        if (! function_exists('sodium_crypto_sign_seed_keypair')) {
            $this->error('The PHP sodium extension is required.');

            return self::FAILURE;
        }

        $path = trim((string) $this->option('out'));
        if ($path === '') {
            $this->error('Pass --out so the private key is written to a protected file, not printed here.');

            return self::FAILURE;
        }

        if (file_exists($path) && ! $this->option('force')) {
            $this->error("Refusing to overwrite {$path}; pass --force to replace it.");

            return self::FAILURE;
        }

        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $keypair = sodium_crypto_sign_seed_keypair($seed);
        $public = sodium_crypto_sign_publickey($keypair);

        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $this->error("Cannot create key directory {$dir}.");

            return self::FAILURE;
        }

        if (file_put_contents($path, base64_encode($seed).PHP_EOL, LOCK_EX) === false) {
            $this->error("Cannot write key file {$path}.");

            return self::FAILURE;
        }
        @chmod($path, 0600);

        $this->info('Endpoint policy signing key written.');
        $this->line('Private seed file: '.$path.' (mode 600; keep offline and backed up separately)');
        $this->line('Policy public key (base64): '.base64_encode($public));
        $this->line('Put the public key in each agent config as policy_public_key.');

        return self::SUCCESS;
    }
}
