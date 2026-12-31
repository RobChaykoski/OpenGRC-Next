<?php

namespace App\Console\Commands\Endpoint;

use App\Console\Commands\Concerns\ResolvesEndpointActor;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:update-job:reject')]
class RejectEndpointUpdateJob extends Command
{
    use ResolvesEndpointActor;

    protected $signature = 'opengrc:endpoint:update-job:reject
                            {job : Endpoint update job id}
                            {--reason= : Rejection reason (required)}
                            {--actor= : Approver email or id (defaults to first admin)}';

    protected $description = 'Reject a pending endpoint update job with a reason';

    public function handle(EndpointAuthorization $authorization): int
    {
        $job = EndpointUpdateJob::query()->find((int) $this->argument('job'));
        if (! $job instanceof EndpointUpdateJob) {
            $this->error('Endpoint update job not found.');

            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('Pass --reason with the rejection reason.');

            return self::FAILURE;
        }
        $actor = $this->resolveEndpointActor((string) $this->option('actor'));
        if (! $actor instanceof User) {
            $this->error('Actor was not found.');

            return self::FAILURE;
        }
        $decision = $authorization->evaluate($actor, 'endpoint.update.reject', [
            'client_id' => (string) $job->client_id,
            'requested_by' => $job->requested_by,
        ], ['require_fresh_mfa' => false]);
        if (! $decision['allowed']) {
            $authorization->logDenial($actor, 'endpoint.update.reject', $decision['reason'] ?? 'denied');
            $this->error('Actor is not authorized to reject this endpoint update job.');

            return self::FAILURE;
        }
        if ($job->status !== EndpointUpdateJob::STATUS_PENDING_APPROVAL) {
            $this->error('Only a pending update job can be rejected.');

            return self::FAILURE;
        }

        $job->forceFill([
            'status' => EndpointUpdateJob::STATUS_REJECTED,
            'decided_by' => $actor->getKey(),
            'decided_at' => now(),
            'decision_note' => $reason,
        ])->save();

        $this->info("Endpoint update job {$job->getKey()} rejected.");
        $this->line('Status: '.$job->status);

        return self::SUCCESS;
    }
}
