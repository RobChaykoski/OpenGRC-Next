<?php

namespace App\Console\Commands\Concerns;

use App\Models\User;

trait ResolvesEndpointActor
{
    protected function resolveEndpointActor(string $identifier): ?User
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return User::query()->where('role', 'admin')->orderBy('id')->first();
        }

        return User::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('email', $identifier);
                if (ctype_digit($identifier)) {
                    $query->orWhere('id', (int) $identifier);
                }
            })
            ->first();
    }
}
