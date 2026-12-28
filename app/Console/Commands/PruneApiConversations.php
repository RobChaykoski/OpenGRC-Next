<?php

namespace App\Console\Commands;

use App\Models\ApiConversationEvent;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:api-conversations:prune')]
class PruneApiConversations extends Command
{
    protected $signature = 'opengrc:api-conversations:prune
                            {--days= : Override the configured retention period}
                            {--dry-run : Report what would be removed without deleting}';

    protected $description = 'Prune API conversation metadata older than the retention window';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = is_numeric($daysOption)
            ? (int) $daysOption
            : (int) config('services.api_conversations.retention_days', 30);

        $days = max(1, $days);
        $cutoff = now()->subDays($days);
        $query = ApiConversationEvent::query()->where('occurred_at', '<', $cutoff);

        if ($this->option('dry-run')) {
            $this->info('Dry run: '.$query->count().' API conversation record(s) older than '.$days.' day(s) would be removed.');

            return self::SUCCESS;
        }

        $removed = $query->delete();
        $this->info("Removed {$removed} API conversation record(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
