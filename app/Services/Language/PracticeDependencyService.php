<?php

namespace App\Services\Language;

use App\Models\Practice;
use InvalidArgumentException;

/**
 * Guard the practice dependency graph against cycles.
 *
 * A depends on B depends on A is not a plan; it is a deadlock. The database
 * cannot express that, so the service checks before every link.
 */
final class PracticeDependencyService
{
    public function wouldCreateCycle(Practice $practice, Practice $dependsOn): bool
    {
        if ($practice->is($dependsOn)) {
            return true;
        }

        $seen = [];
        $queue = [$dependsOn->getKey()];

        while ($queue !== []) {
            $id = array_shift($queue);

            if ($id === $practice->getKey()) {
                return true;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            $next = Practice::query()
                ->whereKey($id)
                ->first()
                ?->dependencies()
                ->pluck('practices.id')
                ->all() ?? [];

            foreach ($next as $dependencyId) {
                $queue[] = $dependencyId;
            }
        }

        return false;
    }

    public function link(Practice $practice, Practice $dependsOn): void
    {
        if ($this->wouldCreateCycle($practice, $dependsOn)) {
            throw new InvalidArgumentException('That dependency would create a cycle.');
        }

        $practice->dependencies()->syncWithoutDetaching([$dependsOn->getKey()]);
    }
}
