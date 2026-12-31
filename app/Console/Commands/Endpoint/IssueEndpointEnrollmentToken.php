<?php

namespace App\Console\Commands\Endpoint;

use App\Console\Commands\Concerns\ResolvesEndpointActor;
use App\Exceptions\EndpointCredentialException;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:enroll-token')]
class IssueEndpointEnrollmentToken extends Command
{
    use ResolvesEndpointActor;

    protected $signature = 'opengrc:endpoint:enroll-token
                            {--client= : Client id the device belongs to}
                            {--asset= : Asset identifier / hostname}
                            {--minutes= : Single-use token TTL (1-15 minutes)}
                            {--actor= : Issuing user email or id (defaults to first admin)}';

    protected $description = 'Issue a single-use endpoint device enrollment token (shown once)';

    public function handle(EndpointAuthorization $authorization, EndpointCredentialService $credentials): int
    {
        $client = trim((string) $this->option('client'));
        $asset = trim((string) $this->option('asset'));
        if ($client === '' || $asset === '') {
            $this->error('Pass --client and --asset.');

            return self::FAILURE;
        }

        $actor = $this->resolveEndpointActor((string) $this->option('actor'));
        if (! $actor instanceof User) {
            $this->error('Actor was not found.');

            return self::FAILURE;
        }

        $decision = $authorization->evaluate($actor, 'endpoint.device.enroll', ['client_id' => $client]);
        if (! $decision['allowed']) {
            $authorization->logDenial($actor, 'endpoint.device.enroll', $decision['reason'] ?? 'denied');
            $this->error('Actor is not authorized to enroll endpoint devices.');

            return self::FAILURE;
        }

        $minutes = $this->option('minutes');
        try {
            $issued = $credentials->issueEnrollmentToken(
                $actor,
                $client,
                $asset,
                $minutes !== null && $minutes !== '' ? (int) $minutes : null,
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (EndpointCredentialException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $token = $issued['token'];
        $this->info('Endpoint enrollment token issued.');
        $this->line('Token ID: '.$token->getKey());
        $this->line('Client: '.$token->client_id);
        $this->line('Asset: '.$token->asset_identifier);
        $this->line('Expires: '.Carbon::parse($token->expires_at)->toIso8601ZuluString());
        $this->line('Token (shown once): '.$issued['plain']);
        $this->warn('Store this token securely; it is not recoverable and expires automatically.');

        return self::SUCCESS;
    }
}
