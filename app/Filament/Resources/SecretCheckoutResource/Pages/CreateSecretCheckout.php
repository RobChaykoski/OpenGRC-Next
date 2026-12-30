<?php

namespace App\Filament\Resources\SecretCheckoutResource\Pages;

use App\Filament\Resources\SecretCheckoutResource;
use App\Models\NonHumanIdentity;
use App\Models\User;
use App\Services\Secrets\SecretCheckoutService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class CreateSecretCheckout extends CreateRecord
{
    protected static string $resource = SecretCheckoutResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $identity = NonHumanIdentity::query()->find($data['non_human_identity_id'] ?? null);

        if (! $identity instanceof NonHumanIdentity) {
            throw ValidationException::withMessages([
                'non_human_identity_id' => 'Select a registered OpenBao secret identity.',
            ]);
        }

        try {
            return app(SecretCheckoutService::class)->request(
                $identity,
                $user,
                (string) ($data['reason'] ?? ''),
                isset($data['token_ttl_minutes']) ? (int) $data['token_ttl_minutes'] : null,
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return SecretCheckoutResource::getUrl('index');
    }
}
