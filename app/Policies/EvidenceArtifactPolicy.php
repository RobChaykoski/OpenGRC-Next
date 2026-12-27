<?php

namespace App\Policies;

use App\Models\EvidenceArtifact;
use App\Models\User;

/**
 * Evidence artifacts are read-only evidence. Any authenticated internal user
 * who can read the evidence browser may inspect an artifact; no role edits or
 * deletes the original identity. Operational quarantine/scan metadata is
 * managed by server-side services.
 */
class EvidenceArtifactPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, EvidenceArtifact $artifact): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EvidenceArtifact $artifact): bool
    {
        return false;
    }

    public function delete(User $user, EvidenceArtifact $artifact): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
