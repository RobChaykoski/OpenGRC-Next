<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\SecretCheckout;
use App\Models\User;
use App\Services\Secrets\OpenBaoCheckoutBroker;
use App\Services\Secrets\SecretCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

class SecretCheckoutController extends Controller
{
    public function claim(
        Request $request,
        SecretCheckout $secretCheckout,
        SecretCheckoutService $service,
    ): JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages(['requester' => 'Authentication is required.']);
        }

        try {
            $issued = $service->claim($secretCheckout, $user);
        } catch (InvalidArgumentException|LogicException|\RuntimeException $exception) {
            throw ValidationException::withMessages(['checkout' => $exception->getMessage()]);
        }

        return response()->json([
            'checkout_id' => $issued['checkout']->getKey(),
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
            'data_path' => app(OpenBaoCheckoutBroker::class)
                ->targetForReference($issued['checkout']->secret_reference)['data_path'],
        ])->header('Cache-Control', 'no-store');
    }
}
