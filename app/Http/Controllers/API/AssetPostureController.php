<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checksum-verified device backup and rotation posture ingestion.
 *
 * A producer sends one posture snapshot for an asset with a SHA-256 over the
 * canonical JSON of posted_at, backup and rotation. Mismatches are rejected so
 * altered or malformed snapshots cannot silently become asset register facts.
 */
class AssetPostureController extends Controller
{
    public function store(Request $request, Asset $asset): JsonResponse
    {
        $validated = $request->validate([
            'sha256' => ['required', 'string', 'size:64'],
            'posted_at' => ['required', 'date'],
            'backup' => ['nullable', 'array'],
            'backup.target' => ['nullable', 'string', 'max:255'],
            'backup.schedule' => ['nullable', 'string', 'max:100'],
            'backup.retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'backup.last_backup_at' => ['nullable', 'date'],
            'backup.last_restore_test_at' => ['nullable', 'date'],
            'backup.status' => ['nullable', 'string', 'in:ok,failed,unknown,not_configured'],
            'backup.checksum_sha256' => ['nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'rotation' => ['nullable', 'array'],
            'rotation.rotation_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'rotation.last_rotated_at' => ['nullable', 'date'],
            'rotation.next_rotation_at' => ['nullable', 'date'],
        ]);

        $payload = [
            'posted_at' => (string) $validated['posted_at'],
            'backup' => $validated['backup'] ?? null,
            'rotation' => $validated['rotation'] ?? null,
        ];
        $digest = hash('sha256', $this->canonical($payload));

        if (! hash_equals($validated['sha256'], $digest)) {
            return response()->json([
                'message' => 'The posture checksum does not match the payload.',
                'errors' => ['sha256' => ['The posture checksum does not match the payload.']],
            ], 422);
        }

        $updates = ['last_audit_date' => CarbonImmutable::parse((string) $validated['posted_at'])->toDateString()];

        if (isset($validated['backup']) && is_array($validated['backup'])) {
            $backup = $validated['backup'];
            $updates += [
                'backup_target' => $backup['target'] ?? null,
                'backup_schedule' => $backup['schedule'] ?? null,
                'backup_retention_days' => $backup['retention_days'] ?? null,
                'last_backup_at' => isset($backup['last_backup_at']) ? CarbonImmutable::parse((string) $backup['last_backup_at']) : null,
                'last_restore_test_at' => isset($backup['last_restore_test_at']) ? CarbonImmutable::parse((string) $backup['last_restore_test_at']) : null,
                'backup_status' => $backup['status'] ?? null,
                'backup_checksum_sha256' => $backup['checksum_sha256'] ?? null,
            ];
        }

        if (isset($validated['rotation']) && is_array($validated['rotation'])) {
            $rotation = $validated['rotation'];
            $lastRotated = isset($rotation['last_rotated_at']) ? CarbonImmutable::parse((string) $rotation['last_rotated_at'])->toDateString() : null;
            $rotationDays = isset($rotation['rotation_days']) ? (int) $rotation['rotation_days'] : null;
            $nextRotation = isset($rotation['next_rotation_at'])
                ? CarbonImmutable::parse((string) $rotation['next_rotation_at'])->toDateString()
                : ($lastRotated !== null && $rotationDays !== null
                    ? CarbonImmutable::parse($lastRotated)->addDays($rotationDays)->toDateString()
                    : null);

            $updates += [
                'rotation_days' => $rotationDays,
                'last_rotated_at' => $lastRotated,
                'next_rotation_at' => $nextRotation,
            ];
        }

        $asset->forceFill($updates)->save();

        return response()->json([
            'asset_id' => $asset->getKey(),
            'asset_tag' => $asset->asset_tag,
            'checksum_verified' => true,
            'sha256' => $digest,
            'backup_status' => $asset->backup_status,
            'next_rotation_at' => $asset->next_rotation_at?->toDateString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonical(array $payload): string
    {
        $sort = function (mixed &$value) use (&$sort): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as &$child) {
                $sort($child);
            }
        };
        $sort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
