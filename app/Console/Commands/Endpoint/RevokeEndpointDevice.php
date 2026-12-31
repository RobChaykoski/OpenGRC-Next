<?php

namespace App\Console\Commands\Endpoint;

use App\Console\Commands\Concerns\ResolvesEndpointActor;
use App\Exceptions\EndpointCredentialException;
use App\Models\EndpointDevice;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:device:revoke')]
class RevokeEndpointDevice extends Command
{
    use ResolvesEndpointActor;

    protected $signature = 'opengrc:endpoint:device:revoke
                            {device : Endpoint device id}
                            {--reason= : Revocation reason (required)}
                            {--actor= : Acting user email or id (defaults to first admin)}';

    protected $description = 'Revoke an endpoint device and all of its credentials immediately';

    public function handle(EndpointAuthorization $authorization, EndpointCredentialService $credentials): int
    {
        $device = EndpointDevice::query()->find((int) $this->argument('device'));
        if (! $device instanceof EndpointDevice) {
            $this->error('Endpoint device not found.');

            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('Pass --reason with the revocation reason.');

            return self::FAILURE;
        }
        $actor = $this->resolveEndpointActor((string) $this->option('actor'));
        if (! $actor instanceof User) {
            $this->error('Actor was not found.');

            return self::FAILURE;
        }
        $decision = $authorization->evaluate($actor, 'endpoint.device.revoke', [
            'client_id' => (string) $device->client_id,
            'asset_identifier' => (string) $device->asset_identifier,
        ]);
        if (! $decision['allowed']) {
            $authorization->logDenial($actor, 'endpoint.device.revoke', $decision['reason'] ?? 'denied');
            $this->error('Actor is not authorized to revoke endpoint devices.');

            return self::FAILURE;
        }

        try {
            $revoked = $credentials->revokeDevice($device, $reason);
        } catch (EndpointCredentialException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Endpoint device {$revoked->getKey()} revoked.");
        $this->line('Client: '.$revoked->client_id);
        $this->line('Asset: '.$revoked->asset_identifier);
        $this->line('Status: '.$revoked->status);

        return self::SUCCESS;
    }
}
