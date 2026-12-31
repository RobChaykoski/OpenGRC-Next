<?php

namespace App\Console\Commands\Endpoint;

use App\Console\Commands\Concerns\ResolvesEndpointActor;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:update-job:request')]
class RequestEndpointUpdateJob extends Command
{
    use ResolvesEndpointActor;

    protected $signature = 'opengrc:endpoint:update-job:request
                            {--client= : Client id}
                            {--asset= : Asset identifier / hostname}
                            {--kind= : windows_update, winget, apt, dnf, brew or softwareupdate}
                            {--id=* : Structured update identifier (repeatable)}
                            {--reason= : Business/change reason}
                            {--maintenance-after= : ISO8601 window start (optional)}
                            {--maintenance-before= : ISO8601 window end (optional)}
                            {--actor= : Requester email or id (defaults to first admin)}';

    protected $description = 'Request a structured endpoint update job (requires independent approval)';

    public function handle(EndpointAuthorization $authorization): int
    {
        $client = trim((string) $this->option('client'));
        $asset = strtolower(trim((string) $this->option('asset')));
        $kind = trim((string) $this->option('kind'));
        $reason = trim((string) $this->option('reason'));
        $identifiers = array_values(array_unique(array_map(
            static fn ($value): string => trim((string) $value),
            array_filter((array) $this->option('id'), static fn ($value): bool => trim((string) $value) !== ''),
        )));

        if ($client === '' || $asset === '' || $reason === '' || $identifiers === []) {
            $this->error('Pass --client, --asset, --reason and at least one --id.');

            return self::FAILURE;
        }
        if (! in_array($kind, EndpointUpdateJob::STRINGABLE_KINDS, true)) {
            $this->error('--kind must be one of: '.implode(', ', EndpointUpdateJob::STRINGABLE_KINDS).'.');

            return self::FAILURE;
        }
        $problem = EndpointUpdateJob::identifierProblem($kind, $identifiers);
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $actor = $this->resolveEndpointActor((string) $this->option('actor'));
        if (! $actor instanceof User) {
            $this->error('Actor was not found.');

            return self::FAILURE;
        }
        $decision = $authorization->evaluate($actor, 'endpoint.update.request', ['client_id' => $client]);
        if (! $decision['allowed']) {
            $authorization->logDenial($actor, 'endpoint.update.request', $decision['reason'] ?? 'denied');
            $this->error('Actor is not authorized to request endpoint update jobs.');

            return self::FAILURE;
        }

        try {
            $after = $this->parseOptionalDate((string) $this->option('maintenance-after'));
            $before = $this->parseOptionalDate((string) $this->option('maintenance-before'));
        } catch (\Throwable) {
            $this->error('Maintenance dates must be valid ISO8601 timestamps.');

            return self::FAILURE;
        }
        if ($after !== null && $before !== null && ! $before->gt($after)) {
            $this->error('--maintenance-before must be after --maintenance-after.');

            return self::FAILURE;
        }

        $job = EndpointUpdateJob::create([
            'client_id' => $client,
            'asset_identifier' => $asset,
            'hostname' => null,
            'kind' => $kind,
            'identifiers' => $identifiers,
            'status' => EndpointUpdateJob::STATUS_PENDING_APPROVAL,
            'reason' => $reason,
            'maintenance_after' => $after,
            'maintenance_before' => $before,
            'requested_by' => $actor->getKey(),
            'requested_at' => now(),
        ]);

        $this->info("Endpoint update job {$job->getKey()} requested.");
        $this->line('Status: '.$job->status);
        $this->line('Identifiers: '.implode(', ', $identifiers));
        $this->line('A different authorized approver must approve it.');

        return self::SUCCESS;
    }

    private function parseOptionalDate(string $value): ?Carbon
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return Carbon::parse($value);
    }
}
