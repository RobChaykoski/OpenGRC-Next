<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Auth\LoginRiskService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\Request;

class RecordFailedLoginRisk
{
    public function handle(Failed $event): void
    {
        $request = request();

        if (! $request instanceof Request) {
            return;
        }

        $email = is_array($event->credentials)
            ? ($event->credentials['email'] ?? null)
            : null;

        $user = $event->user instanceof User ? $event->user : null;

        app(LoginRiskService::class)->recordFailedLogin(
            $request,
            is_string($email) ? $email : null,
            $user
        );
    }
}
