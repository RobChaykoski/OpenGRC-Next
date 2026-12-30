<?php

namespace App\Console\Commands;

use App\Models\SecretCheckout;
use App\Services\Secrets\SecretCheckoutService;
use Illuminate\Console\Command;

class ExpireSecretCheckouts extends Command
{
    protected $signature = 'opengrc:openbao:checkouts:expire
                            {--dry-run : Report how many would expire without changing state}';

    protected $description = 'Expire approved checkouts whose authorization lapsed and issued tokens past their TTL';

    public function handle(SecretCheckoutService $service): int
    {
        if ($this->option('dry-run')) {
            $count = SecretCheckout::query()
                ->where(function ($query): void {
                    $query->where(function ($q): void {
                        $q->where('status', SecretCheckout::STATUS_APPROVED)
                            ->whereNotNull('authorization_expires_at')
                            ->where('authorization_expires_at', '<', now());
                    })->orWhere(function ($q): void {
                        $q->where('status', SecretCheckout::STATUS_ISSUED)
                            ->whereNotNull('token_expires_at')
                            ->where('token_expires_at', '<', now());
                    });
                })
                ->count();

            $this->info("Would expire {$count} secret checkout(s).");

            return self::SUCCESS;
        }

        $count = $service->expire();
        $this->info("Expired {$count} secret checkout(s).");

        return self::SUCCESS;
    }
}
