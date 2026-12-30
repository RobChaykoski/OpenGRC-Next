<?php

namespace App\Services\Secrets;

use App\Enums\UserRole;
use App\Models\NonHumanIdentity;
use App\Models\SecretCheckout;
use App\Models\User;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use LogicException;

/**
 * Request -> independent admin approval -> one-time short-lived checkout token.
 *
 * The requester may claim only their own approved request. An approval expires
 * even if it was never claimed, and an issued token expires after its TTL.
 */
class SecretCheckoutService
{
    public function __construct(protected OpenBaoCheckoutBroker $broker) {}

    public function request(NonHumanIdentity $identity, User $requester, string $reason, ?int $ttlMinutes = null): SecretCheckout
    {
        $reference = trim((string) $identity->secret_reference);

        if ($reference === '') {
            throw new InvalidArgumentException('This identity has no OpenBao secret reference.');
        }

        $this->broker->targetForReference($reference);

        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new InvalidArgumentException('A checkout request needs a reason of at least 10 characters.');
        }

        $maxTtl = max(1, (int) config('services.openbao.checkout_max_ttl_minutes', 15));
        $ttlMinutes = max(1, min($ttlMinutes ?? 5, $maxTtl));

        return SecretCheckout::create([
            'non_human_identity_id' => $identity->getKey(),
            'secret_reference' => $reference,
            'requested_by' => $requester->getKey(),
            'status' => SecretCheckout::STATUS_REQUESTED,
            'reason' => $reason,
            'token_ttl_minutes' => $ttlMinutes,
        ]);
    }

    public function approve(SecretCheckout $checkout, User $approver, ?string $notes = null): SecretCheckout
    {
        $this->assertRequested($checkout);
        $this->assertApprover($checkout, $approver);

        $checkout->forceFill([
            'status' => SecretCheckout::STATUS_APPROVED,
            'approved_by' => $approver->getKey(),
            'decided_at' => now(),
            'authorization_expires_at' => now()->addMinutes(max(1, (int) config('services.openbao.checkout_authorization_minutes', 30))),
            'decision_notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ])->save();

        return $checkout->refresh();
    }

    public function deny(SecretCheckout $checkout, User $approver, ?string $notes = null): SecretCheckout
    {
        $this->assertRequested($checkout);
        $this->assertApprover($checkout, $approver);

        $checkout->forceFill([
            'status' => SecretCheckout::STATUS_DENIED,
            'approved_by' => $approver->getKey(),
            'decided_at' => now(),
            'decision_notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ])->save();

        return $checkout->refresh();
    }

    /**
     * @return array{token: string, expires_at: CarbonInterface, checkout: SecretCheckout}
     */
    public function claim(SecretCheckout $checkout, User $requester): array
    {
        if ($checkout->status !== SecretCheckout::STATUS_APPROVED) {
            throw new LogicException('Only an approved checkout can be claimed.');
        }

        if ((int) $checkout->requested_by !== (int) $requester->getKey()) {
            throw new LogicException('Only the requester can claim this checkout token.');
        }

        if ($checkout->authorization_expires_at === null || $checkout->authorization_expires_at->isPast()) {
            $checkout->forceFill(['status' => SecretCheckout::STATUS_EXPIRED])->save();

            throw new LogicException('The checkout authorization has expired.');
        }

        $issued = $this->broker->issue($checkout->secret_reference, (int) $checkout->token_ttl_minutes);

        $checkout->forceFill([
            'status' => SecretCheckout::STATUS_ISSUED,
            'issued_at' => now(),
            'token_expires_at' => $issued['expires_at'],
            'openbao_policy_name' => $issued['policy_name'],
            'openbao_accessor' => $issued['accessor'],
        ])->save();

        return [
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'checkout' => $checkout->refresh(),
        ];
    }

    public function expire(): int
    {
        $expiredApprovals = SecretCheckout::query()
            ->where('status', SecretCheckout::STATUS_APPROVED)
            ->whereNotNull('authorization_expires_at')
            ->where('authorization_expires_at', '<', now())
            ->update(['status' => SecretCheckout::STATUS_EXPIRED]);

        $expiredTokens = SecretCheckout::query()
            ->where('status', SecretCheckout::STATUS_ISSUED)
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<', now())
            ->update(['status' => SecretCheckout::STATUS_EXPIRED]);

        return $expiredApprovals + $expiredTokens;
    }

    protected function assertRequested(SecretCheckout $checkout): void
    {
        if ($checkout->status !== SecretCheckout::STATUS_REQUESTED) {
            throw new LogicException('Only a requested checkout can be decided.');
        }
    }

    protected function assertApprover(SecretCheckout $checkout, User $approver): void
    {
        if ((int) $checkout->requested_by === (int) $approver->getKey()) {
            throw new InvalidArgumentException('Separation of duties: the approver cannot be the requester.');
        }

        if ($approver->role !== UserRole::Admin) {
            throw new InvalidArgumentException('Only an administrator can decide a secret checkout.');
        }
    }
}
