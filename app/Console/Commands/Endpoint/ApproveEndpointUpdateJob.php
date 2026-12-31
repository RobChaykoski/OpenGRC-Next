<?php

namespace App\Console\Commands\Endpoint;

use App\Console\Commands\Concerns\ResolvesEndpointActor;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:endpoint:update-job:approve')]
class ApproveEndpointUpdateJob extends Command
{
    use ResolvesEndpointActor;

    protected $signature = 'opengrc:endpoint:update-job:approve
                            {job : Endpoint update job id}
                            {--actor= : Approver email or id (defaults to first admin)}';

    protected $description = 'Approve a pending endpoint update job (different person from requester)';

    public function handle(EndpointAuthorization $authorization): int
    {
        $job = EndpointUpdateJob::query()->find((int) $this->argument('job'));
        if (! $job instanceof EndpointUpdateJob) {
            $this->error('Endpoint update job not found.');

            return self::FAILURE;
        }
        $actor = $this->resolveEndpointActor((string) $this->option('actor'));
        if (! $actor instanceof User) {
            $this->error('Actor was not found.');

            return self::FAILURE;
        }
        $decision = $authorization->evaluate($actor, 'endpoint.update.approve', [
            'client_id' => (string) $job->client_id,
            'requested_by' => $job->requested_by,
        ], ['require_fresh_mfa' => false]);
        if (! $decision['allowed']) {
            $authorization->logDenial($actor, 'endpoint.update.approve', $decision['reason'] ?? 'denied');
            $this->error('Actor is not authorized to approve this endpoint update job.');

            return self::FAILURE;
        }
        if ($job->status !== EndpointUpdateJob::STATUS_PENDING_APPROVAL) {
            $this->error('Only a pending update job can be approved.');

            return self::FAILURE;
        }

        $job->forceFill([
            'status' => EndpointUpdateJob::STATUS_APPROVED,
            'decided_by' => $actor->getKey(),
            'decided_at' => now(),
        ])->save();

        $this->info("Endpoint update job {$job->getKey()} approved.");
        $this->line('Status: '.$job->status);

        return self::SUCCESS;
    }
}
