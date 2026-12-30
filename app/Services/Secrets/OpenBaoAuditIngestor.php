<?php

namespace App\Services\Secrets;

use App\Models\OpenBaoAuditEvent;
use App\Models\SecretCheckout;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Ingest metadata-only OpenBao KV data-path audit events.
 *
 * Event fields are deliberately limited to path, operation, token display
 * name/policies, HMAC accessor hash and result. No secret value or request body
 * is accepted or stored.
 */
class OpenBaoAuditIngestor
{
    /** OpenBao policies used by known machine consumers. */
    public const SERVICE_POLICIES = [
        'opengrc-evidence-secrets',
        'certbot-cloudflare-dns',
        'openbao-raft-backup',
        'openbao-metadata-reader',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{accepted: int, duplicates: int}
     */
    public function ingest(array $events): array
    {
        $accepted = 0;
        $duplicates = 0;

        foreach ($events as $event) {
            $id = trim((string) ($event['audit_request_id'] ?? ''));

            if ($id === '') {
                continue;
            }

            if (OpenBaoAuditEvent::query()->where('audit_request_id', $id)->exists()) {
                $duplicates++;

                continue;
            }

            $policies = array_values(array_unique(array_filter(array_map(
                fn (mixed $policy): string => is_string($policy) ? trim($policy) : '',
                is_array($event['token_policies'] ?? null) ? $event['token_policies'] : [],
            ))));

            $checkoutPolicy = collect($policies)->first(fn (string $policy): bool => str_starts_with($policy, 'checkout-'));
            $checkout = is_string($checkoutPolicy)
                ? SecretCheckout::query()->where('openbao_policy_name', $checkoutPolicy)->first()
                : null;

            $actorClass = match (true) {
                $checkout instanceof SecretCheckout => OpenBaoAuditEvent::ACTOR_MANUAL_AUTHORIZED,
                array_intersect($policies, self::SERVICE_POLICIES) !== [] => OpenBaoAuditEvent::ACTOR_SERVICE,
                in_array('root', $policies, true) => OpenBaoAuditEvent::ACTOR_BREAK_GLASS,
                default => OpenBaoAuditEvent::ACTOR_MANUAL_UNAPPROVED,
            };

            $occurredAt = CarbonImmutable::parse((string) $event['occurred_at'])->utc();
            $displayName = $this->nullableString($event['token_display_name'] ?? null, 191);
            $accessorHash = $this->nullableString($event['token_accessor_hash'] ?? null, 191);
            $remoteAddress = $this->nullableString($event['remote_address'] ?? null, 64);

            try {
                OpenBaoAuditEvent::create([
                    'audit_request_id' => $id,
                    'occurred_at' => $occurredAt,
                    'operation' => (string) $event['operation'],
                    'path' => (string) $event['path'],
                    'allowed' => (bool) ($event['allowed'] ?? false),
                    'token_display_name' => $displayName,
                    'token_policies' => $policies,
                    'token_accessor_hash' => $accessorHash,
                    'remote_address' => $remoteAddress,
                    'actor_class' => $actorClass,
                    'event_sha256' => hash('sha256', json_encode([
                        'audit_request_id' => $id,
                        'occurred_at' => $occurredAt->toIso8601ZuluString(),
                        'operation' => (string) $event['operation'],
                        'path' => (string) $event['path'],
                        'allowed' => (bool) ($event['allowed'] ?? false),
                        'token_display_name' => $displayName,
                        'token_policies' => $policies,
                        'token_accessor_hash' => $accessorHash,
                        'remote_address' => $remoteAddress,
                        'actor_class' => $actorClass,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                    'secret_checkout_id' => $checkout?->getKey(),
                ]);
                $accepted++;
            } catch (QueryException) {
                // A replay raced another shipper; the unique index wins.
                $duplicates++;
            }
        }

        return ['accepted' => $accepted, 'duplicates' => $duplicates];
    }

    protected function nullableString(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $limit);
    }
}
