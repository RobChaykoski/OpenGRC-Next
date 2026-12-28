<?php

namespace App\Filament\Pages;

use App\Models\CommandCentreAction;
use App\Models\ServiceStatusSnapshot;
use App\Services\CommandCentre\CommandCentreAuthorizer;
use App\Services\CommandCentre\ServiceProbe;
use App\Services\Connectivity\ApiConversationRecorder;
use App\Services\Dashboard\DashboardData;
use Closure;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class Dashboard extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = -2;

    protected string $view = 'filament.pages.dashboard';

    public function getTitle(): string|Htmlable
    {
        return __('dashboard.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    protected function getViewData(): array
    {
        return app(DashboardData::class)->forUser(auth()->user());
    }

    public function probeServices(): void
    {
        $this->runControlAction('probe_services', null, function (): string {
            $results = app(ServiceProbe::class)->probeAll();
            $counts = ['healthy' => 0, 'degraded' => 0, 'down' => 0, 'unknown' => 0];

            foreach ($results as $snapshot) {
                $counts[$snapshot->status] = ($counts[$snapshot->status] ?? 0) + 1;
            }

            return __('command_centre.action_notifications.probed', [
                'count' => count($results),
                'healthy' => $counts['healthy'],
                'degraded' => $counts['degraded'],
                'down' => $counts['down'],
            ]);
        });
    }

    public function probeService(string $serviceKey): void
    {
        $this->runControlAction('probe_services', $serviceKey, function () use ($serviceKey): string {
            $snapshot = app(ServiceProbe::class)->probeOne($serviceKey);

            if (! $snapshot instanceof ServiceStatusSnapshot) {
                throw new RuntimeException('Service is not registered for probing.');
            }

            $prefix = 'command_centre.services.'.$serviceKey.'.label';
            $label = __($prefix);
            $label = is_string($label) && $label !== $prefix ? $label : $serviceKey;

            return __('command_centre.action_notifications.service_probed', [
                'service' => $label,
                'status' => __('command_centre.statuses.'.$snapshot->status),
                'latency' => $snapshot->latency_ms ?? '—',
            ]);
        });
    }

    public function runValidation(): void
    {
        $this->runControlAction('run_validation', null, function (): string {
            $exit = Artisan::call('opengrc:evidence:validate');

            if ($exit !== 0) {
                throw new RuntimeException('Evidence validation did not complete successfully.');
            }

            return __('command_centre.action_notifications.validation_finished');
        });
    }

    public function runEvidenceCollection(): void
    {
        $this->runControlAction('run_collection', null, function (): string {
            $exit = Artisan::call('opengrc:evidence:collect');

            if ($exit !== 0) {
                throw new RuntimeException('Evidence collection did not complete successfully.');
            }

            return __('command_centre.action_notifications.collection_finished');
        });
    }

    public function syncOpenBao(): void
    {
        $this->runControlAction('sync_openbao', null, function (): string {
            $exit = Artisan::call('opengrc:openbao:sync');

            if ($exit !== 0) {
                throw new RuntimeException('OpenBao metadata sync did not complete successfully.');
            }

            return __('command_centre.action_notifications.openbao_finished');
        });
    }

    private function runControlAction(string $action, ?string $serviceKey, Closure $callback): void
    {
        $user = auth()->user();

        if ($user === null) {
            return;
        }

        $decision = app(CommandCentreAuthorizer::class)->decide($user, $action, $serviceKey);

        if (! $decision->allowed) {
            $this->recordAction((int) $user->getKey(), $action, $serviceKey, 'denied', $decision->reasonLabel());

            Notification::make()
                ->title(__('command_centre.action_notifications.denied_title'))
                ->body($decision->reasonLabel())
                ->danger()
                ->send();

            return;
        }

        $throttleKey = 'command-centre:'.$action.':'.$user->getKey().($serviceKey !== null ? ':'.$serviceKey : '');

        if (! Cache::add($throttleKey, true, now()->addSeconds(10))) {
            Notification::make()
                ->title(__('command_centre.action_notifications.throttled'))
                ->warning()
                ->send();

            return;
        }

        try {
            $detail = $callback();
            $detail = $this->safeDetail($detail);
            $this->recordAction((int) $user->getKey(), $action, $serviceKey, 'succeeded', $detail);

            Notification::make()
                ->title(__('command_centre.action_notifications.completed_title'))
                ->body($detail)
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $detail = $this->safeDetail($exception->getMessage());
            $this->recordAction((int) $user->getKey(), $action, $serviceKey, 'failed', $detail);

            Notification::make()
                ->title(__('command_centre.action_notifications.failed_title'))
                ->body($detail)
                ->danger()
                ->send();
        }
    }

    private function recordAction(int $userId, string $action, ?string $serviceKey, string $outcome, string $detail): void
    {
        try {
            CommandCentreAction::create([
                'user_id' => $userId,
                'action' => $action,
                'service_key' => $serviceKey,
                'outcome' => $outcome,
                'detail' => mb_substr($detail, 0, 500),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // The action result is still returned to the operator if auditing fails.
        }
    }

    private function safeDetail(string $detail): string
    {
        return app(ApiConversationRecorder::class)->sanitizeError($detail);
    }
}
