<?php

namespace App\Services\Dashboard;

use App\Enums\AccessReviewDecision as DecisionType;
use App\Enums\AccessReviewStatus;
use App\Enums\Applicability;
use App\Enums\ControlStatus;
use App\Enums\Effectiveness;
use App\Enums\ExceptionStatus;
use App\Enums\NonHumanIdentityStatus;
use App\Enums\PrivacyRequestStatus;
use App\Enums\WorkflowStatus;
use App\Filament\Pages\DetectionEfficacy;
use App\Filament\Pages\Estate;
use App\Filament\Pages\FrameworkMatrix;
use App\Filament\Pages\MyApprovals;
use App\Filament\Pages\MyAttestations;
use App\Filament\Pages\MyPolicies;
use App\Filament\Resources\AccessReviewResource;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\ControlResource;
use App\Filament\Resources\ExceptionResource;
use App\Filament\Resources\FindingResource;
use App\Filament\Resources\ImplementationResource;
use App\Filament\Resources\NonHumanIdentityResource;
use App\Filament\Resources\PrivacyRequestResource;
use App\Filament\Resources\RiskResource;
use App\Filament\Resources\SbomDocumentResource;
use App\Models\AccessReview;
use App\Models\AccessReviewDecision;
use App\Models\ApprovalRequestStep;
use App\Models\Audit;
use App\Models\CanonicalFramework;
use App\Models\Control;
use App\Models\ControlAttestation;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\ExceptionRecord;
use App\Models\Finding;
use App\Models\Implementation;
use App\Models\IntegrityCheck;
use App\Models\NonHumanIdentity;
use App\Models\Policy;
use App\Models\PolicyAcknowledgement;
use App\Models\PrivacyRequest;
use App\Models\Risk;
use App\Models\SoftwareVulnerability;
use App\Models\User;
use App\Services\CommandCentre\CommandCentreOverview;
use App\Services\Detection\DetectionPostureOverview;
use App\Services\Integrity\IntegrityVerifier;
use App\Services\Metrics\OutcomeMetricProjector;
use App\Services\Scoping\AssuranceScore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Permission-aware, read-only data for the command-center dashboard.
 *
 * Every count and list is derived from existing registers and evidence. This
 * service does not make a compliance decision; status labels come from the
 * enums and metrics that already own those definitions.
 */
final class DashboardData
{
    public function __construct(
        private readonly OutcomeMetricProjector $outcomes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $can = static fn (string $model): bool => Gate::forUser($user)->allows('viewAny', $model);

        $stats = $this->programmeStats();
        $controls = $this->controlsEffectiveness();
        $implementations = $this->implementationsEffectiveness();
        $assurance = $this->assuranceScore();

        $failedChecks = $can(ControlValidationRule::class)
            ? ControlValidation::query()
                ->where('status', ControlStatus::Failed)
                ->where('evaluated_at', '>=', now()->subDay())
                ->count()
            : 0;
        $unknownChecks = $can(ControlValidationRule::class)
            ? ControlValidation::query()
                ->where('status', ControlStatus::Unknown)
                ->where('evaluated_at', '>=', now()->subDay())
                ->count()
            : 0;

        $openFindings = $can(Finding::class) ? Finding::query()->open()->count() : 0;
        $overdueFindings = $can(Finding::class)
            ? Finding::query()->open()->whereNotNull('due_at')->where('due_at', '<', now())->count()
            : 0;

        $evidence = $can(EvidenceRecord::class) ? $this->evidenceSummary() : null;
        $detection = $can(EvidenceRecord::class) ? app(DetectionPostureOverview::class)->build() : null;
        $integrity = $this->integritySummary();
        $integrityOverall = $this->integrityOverall();

        $pillars = [
            'compliance' => [
                'key' => 'compliance',
                'icon' => 'heroicon-o-clipboard-document-check',
                'label' => __('story.pillars.compliance.label'),
                'summary' => __('story.pillars.compliance.summary'),
                'body' => __('story.pillars.compliance.body'),
                'action' => __('story.pillars.compliance.action'),
                'count' => $can(Control::class) ? Control::query()->count() : null,
                'count_label' => __('story.stats.controls'),
                'url' => $can(Control::class) ? ControlResource::getUrl() : null,
            ],
            'testing' => [
                'key' => 'testing',
                'icon' => 'heroicon-o-beaker',
                'label' => __('story.pillars.testing.label'),
                'summary' => __('story.pillars.testing.summary'),
                'body' => __('story.pillars.testing.body'),
                'action' => __('story.pillars.testing.action'),
                'count' => $can(Audit::class) ? Audit::query()->count() : null,
                'count_label' => __('story.stats.audits'),
                'url' => $can(Audit::class) ? AuditResource::getUrl() : null,
            ],
            'verification' => [
                'key' => 'verification',
                'icon' => 'heroicon-o-shield-check',
                'label' => __('story.pillars.verification.label'),
                'summary' => __('story.pillars.verification.summary'),
                'body' => __('story.pillars.verification.body'),
                'action' => __('story.pillars.verification.action'),
                'count' => $can(Finding::class) ? $openFindings : null,
                'count_label' => __('story.stats.open_findings'),
                'url' => FrameworkMatrix::getUrl(),
            ],
        ];

        return [
            'user' => $user,
            'firstName' => $this->firstName($user),
            'role' => $user->role?->getLabel() ?? '',
            'stats' => $stats,
            'assurance' => $assurance,
            'controls' => $controls,
            'implementations' => $implementations,
            'evidence' => $evidence,
            'integrity' => $integrity,
            'integrity_overall' => $integrityOverall,
            'failed_checks' => $failedChecks,
            'unknown_checks' => $unknownChecks,
            'open_findings' => $openFindings,
            'overdue_findings' => $overdueFindings,
            'pillars' => $pillars,
            'first_run' => $this->isFirstRun(),
            'outcomes' => $this->outcomes->all(),
            'outcome_definitions' => $this->outcomes->definitions(),
            'detection' => $detection,
            'queue' => $this->workQueue($user),
            'attention' => $this->attentionItems($can, $failedChecks, $unknownChecks, $overdueFindings),
            'todo_items' => $this->todoItems($user),
            'findings' => $can(Finding::class) ? $this->recentFindings() : [],
            'audits' => $can(Audit::class) ? $this->recentAudits() : [],
            'command_centre' => app(CommandCentreOverview::class)->forUser($user),
            'links' => [
                'findings' => $can(Finding::class) ? FindingResource::getUrl() : null,
                'matrix' => FrameworkMatrix::getUrl(),
                'estate' => Estate::getUrl(),
                'evidence' => $can(EvidenceRecord::class) ? url('/app/evidence-records') : null,
                'detection' => $can(EvidenceRecord::class) ? DetectionEfficacy::getUrl() : null,
                'controls' => $can(Control::class) ? ControlResource::getUrl() : null,
                'audits' => $can(Audit::class) ? AuditResource::getUrl() : null,
            ],
        ];
    }

    /**
     * @return array{controls_in_scope: int, implementations: int, audits_in_progress: int, audits_completed: int}
     */
    private function programmeStats(): array
    {
        $stats = DB::selectOne('
            SELECT
                (SELECT COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) FROM audits) as audits_in_progress,
                (SELECT COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) FROM audits) as audits_completed,
                (SELECT COUNT(*) FROM implementations) as implementations,
                (SELECT COUNT(*) FROM controls WHERE standard_id IN (SELECT id FROM standards WHERE status = ?) AND applicability != ?) as controls_in_scope
        ', [
            WorkflowStatus::INPROGRESS->value,
            WorkflowStatus::COMPLETED->value,
            'In Scope',
            Applicability::NOTAPPLICABLE->value,
        ]);

        return [
            'controls_in_scope' => (int) $stats->controls_in_scope,
            'implementations' => (int) $stats->implementations,
            'audits_in_progress' => (int) $stats->audits_in_progress,
            'audits_completed' => (int) $stats->audits_completed,
        ];
    }

    /**
     * @return array{effective: int, partial: int, ineffective: int, unknown: int, total: int}
     */
    private function controlsEffectiveness(): array
    {
        $counts = DB::selectOne('
            SELECT
                COALESCE(SUM(CASE WHEN effectiveness = ? AND applicability = ? THEN 1 ELSE 0 END), 0) as effective,
                COALESCE(SUM(CASE WHEN effectiveness = ? AND applicability = ? THEN 1 ELSE 0 END), 0) as partial,
                COALESCE(SUM(CASE WHEN effectiveness = ? AND applicability = ? THEN 1 ELSE 0 END), 0) as ineffective,
                COALESCE(SUM(CASE WHEN effectiveness = ? AND applicability != ? THEN 1 ELSE 0 END), 0) as unknown
            FROM controls
            WHERE standard_id IN (SELECT id FROM standards WHERE status = ?)
        ', [
            Effectiveness::EFFECTIVE->value, Applicability::APPLICABLE->value,
            Effectiveness::PARTIAL->value, Applicability::APPLICABLE->value,
            Effectiveness::INEFFECTIVE->value, Applicability::APPLICABLE->value,
            Effectiveness::UNKNOWN->value, Applicability::NOTAPPLICABLE->value,
            'In Scope',
        ]);

        $result = [
            'effective' => (int) $counts->effective,
            'partial' => (int) $counts->partial,
            'ineffective' => (int) $counts->ineffective,
            'unknown' => (int) $counts->unknown,
        ];
        $result['total'] = array_sum($result);

        return $result;
    }

    /**
     * @return array{effective: int, partial: int, ineffective: int, unknown: int, total: int}
     */
    private function implementationsEffectiveness(): array
    {
        $counts = Implementation::selectRaw('
            SUM(CASE WHEN effectiveness = ? THEN 1 ELSE 0 END) as effective,
            SUM(CASE WHEN effectiveness = ? THEN 1 ELSE 0 END) as partial,
            SUM(CASE WHEN effectiveness = ? THEN 1 ELSE 0 END) as ineffective,
            SUM(CASE WHEN effectiveness = ? THEN 1 ELSE 0 END) as unknown
        ', [
            Effectiveness::EFFECTIVE->value,
            Effectiveness::PARTIAL->value,
            Effectiveness::INEFFECTIVE->value,
            Effectiveness::UNKNOWN->value,
        ])->first();

        $result = [
            'effective' => (int) ($counts->effective ?? 0),
            'partial' => (int) ($counts->partial ?? 0),
            'ineffective' => (int) ($counts->ineffective ?? 0),
            'unknown' => (int) ($counts->unknown ?? 0),
        ];
        $result['total'] = array_sum($result);

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function assuranceScore(): ?array
    {
        $framework = CanonicalFramework::query()->orderBy('priority')->orderBy('name')->first();

        if ($framework === null) {
            return null;
        }

        $score = app(AssuranceScore::class)->forFramework($framework->code);

        if ($score === null) {
            return null;
        }

        $snapshots = DB::table('assurance_snapshots')
            ->where('framework_code', $framework->code)
            ->where('snapshot_date', '>=', now()->subDays(30)->startOfDay())
            ->orderBy('snapshot_date')
            ->get(['snapshot_date', 'score']);

        $trend = null;

        if ($snapshots->count() >= 2) {
            $first = $snapshots->first();
            $last = $snapshots->last();
            $trend = [
                'change' => (int) $last->score - (int) $first->score,
                'days' => (int) CarbonImmutable::parse($first->snapshot_date)->diffInDays(CarbonImmutable::parse($last->snapshot_date)),
            ];
        }

        return $score + ['trend' => $trend];
    }

    /**
     * @return array{records: int, last_collected: string|null}
     */
    private function evidenceSummary(): array
    {
        $last = EvidenceRecord::query()->max('collected_at');

        return [
            'records' => EvidenceRecord::query()->count(),
            'last_collected' => $last !== null ? CarbonImmutable::parse((string) $last)->diffForHumans() : null,
        ];
    }

    /**
     * @return array<int, array{key: string, label: string, status: mixed, summary: string|null, checked_at: string|null}>
     */
    private function integritySummary(): array
    {
        $rows = [];

        foreach (IntegrityVerifier::CHECKS as $check) {
            $run = IntegrityCheck::latestFor($check);

            $rows[] = [
                'key' => $check,
                'label' => __('dashboard.evidence.ledger_'.$check),
                'status' => $run?->status,
                'summary' => $run?->summary,
                'checked_at' => $run?->checked_at?->diffForHumans(),
            ];
        }

        return $rows;
    }

    /**
     * Overall chain health: a stopped schedule is attention, a missing chain is
     * never shown as intact, and a broken chain is failed.
     *
     * @return array{value: string, description: string, color: string}
     */
    private function integrityOverall(): array
    {
        $runs = collect(IntegrityVerifier::CHECKS)
            ->mapWithKeys(fn (string $check): array => [$check => IntegrityCheck::latestFor($check)]);

        $staleWindow = (int) config('integrity.stale_after_hours', 26);
        $staleAfter = now()->subHours($staleWindow);
        $latest = $runs->filter()->sortByDesc(fn (IntegrityCheck $run) => $run->checked_at)->first();
        $oldest = $runs->filter()->sortBy(fn (IntegrityCheck $run) => $run->checked_at)->first();
        $failed = $runs->first(fn (?IntegrityCheck $run): bool => (bool) $run?->failed());
        $warned = $runs->first(fn (?IntegrityCheck $run): bool => (bool) $run?->warned());
        $missing = $runs->contains(fn (?IntegrityCheck $run): bool => $run === null);
        $stale = $staleWindow > 0 && ($oldest?->checked_at?->lt($staleAfter) ?? false);

        if ($failed instanceof IntegrityCheck) {
            return [
                'value' => __('integrity.widget.value.fail'),
                'description' => __('integrity.widget.description.issue', ['summary' => $failed->summary]),
                'color' => 'danger',
            ];
        }

        if ($missing || $latest === null) {
            return [
                'value' => __('integrity.widget.value.never'),
                'description' => __('integrity.widget.description.never'),
                'color' => 'gray',
            ];
        }

        if ($stale) {
            return [
                'value' => __('integrity.widget.value.warn'),
                'description' => __('integrity.widget.description.stale', ['time' => $oldest->checked_at->diffForHumans()]),
                'color' => 'warning',
            ];
        }

        if ($warned instanceof IntegrityCheck) {
            return [
                'value' => __('integrity.widget.value.warn'),
                'description' => __('integrity.widget.description.issue', ['summary' => $warned->summary]),
                'color' => 'warning',
            ];
        }

        return [
            'value' => __('integrity.widget.value.pass'),
            'description' => __('integrity.widget.description.last_run', ['time' => $latest->checked_at->diffForHumans()]),
            'color' => 'success',
        ];
    }

    private function isFirstRun(): bool
    {
        return Control::query()->doesntExist() && Audit::query()->doesntExist();
    }

    /**
     * @return array<int, array{key: string, label: string, hint: string, count: int, url: string, icon: string}>
     */
    private function workQueue(User $user): array
    {
        $policies = Policy::query()
            ->where(function ($query): void {
                $query->whereNull('retired_date')->orWhere('retired_date', '>=', today());
            })
            ->where(function ($query): void {
                $query->whereNull('effective_date')->orWhere('effective_date', '<=', today());
            })
            ->get();

        $acknowledgements = PolicyAcknowledgement::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('acknowledged_at')
            ->get()
            ->unique('policy_id')
            ->keyBy('policy_id');

        $policyOutstanding = $policies->filter(function (Policy $policy) use ($acknowledgements): bool {
            $acknowledgement = $acknowledgements->get($policy->getKey());

            return $acknowledgement === null || $acknowledgement->policy_revision !== $policy->currentRevision();
        })->count();

        $attestationsDue = ControlAttestation::query()
            ->pending()
            ->whereHas('implementation', fn ($query) => $query->where('implementation_owner_id', $user->getKey()))
            ->count();

        $approvalsDue = ApprovalRequestStep::query()
            ->pending()
            ->where('approver_id', $user->getKey())
            ->whereHas('request', fn ($query) => $query->where('status', 'pending'))
            ->get()
            ->filter(fn (ApprovalRequestStep $step): bool => $step->isCurrent())
            ->count();

        return [
            [
                'key' => 'policies',
                'label' => __('dashboard.queue.policies'),
                'hint' => __('dashboard.queue.policies_hint'),
                'count' => $policyOutstanding,
                'url' => MyPolicies::getUrl(),
                'icon' => 'heroicon-o-document-check',
            ],
            [
                'key' => 'attestations',
                'label' => __('dashboard.queue.attestations'),
                'hint' => __('dashboard.queue.attestations_hint'),
                'count' => $attestationsDue,
                'url' => MyAttestations::getUrl(),
                'icon' => 'heroicon-o-check-badge',
            ],
            [
                'key' => 'approvals',
                'label' => __('dashboard.queue.approvals'),
                'hint' => __('dashboard.queue.approvals_hint'),
                'count' => $approvalsDue,
                'url' => MyApprovals::getUrl(),
                'icon' => 'heroicon-o-clipboard-document-check',
            ],
        ];
    }

    /**
     * @param  callable(string): bool  $can
     * @return array<int, array{key: string, label: string, hint: string, count: int, url: string, tone: string, icon: string}>
     */
    private function attentionItems(callable $can, int $failedChecks, int $unknownChecks, int $overdueFindings): array
    {
        $items = [];

        if ($can(ControlValidationRule::class)) {
            $items[] = [
                'key' => 'failed_checks',
                'label' => __('dashboard.attention_items.failed_checks'),
                'hint' => __('dashboard.attention_items.failed_checks_hint'),
                'count' => $failedChecks,
                'url' => FrameworkMatrix::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-x-circle',
            ];
            $items[] = [
                'key' => 'unknown_checks',
                'label' => __('dashboard.attention_items.unknown_checks'),
                'hint' => __('dashboard.attention_items.unknown_checks_hint'),
                'count' => $unknownChecks,
                'url' => FrameworkMatrix::getUrl(),
                'tone' => 'warning',
                'icon' => 'heroicon-o-question-mark-circle',
            ];
        }

        if ($can(Finding::class)) {
            $items[] = [
                'key' => 'overdue_findings',
                'label' => __('dashboard.attention_items.overdue_findings'),
                'hint' => __('dashboard.attention_items.overdue_findings_hint'),
                'count' => $overdueFindings,
                'url' => FindingResource::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-exclamation-triangle',
            ];
        }

        if ($can(Implementation::class)) {
            $items[] = [
                'key' => 'tests_overdue',
                'label' => __('dashboard.attention_items.tests_overdue'),
                'hint' => __('dashboard.attention_items.tests_overdue_hint'),
                'count' => Implementation::query()->testOverdue()->count(),
                'url' => ImplementationResource::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-beaker',
            ];
        }

        if ($can(AccessReview::class)) {
            $decisions = AccessReviewDecision::query()
                ->where('decision', DecisionType::Pending->value)
                ->whereHas('review', fn ($query) => $query->where('status', AccessReviewStatus::Active->value))
                ->count();
            $items[] = [
                'key' => 'access_decisions',
                'label' => __('dashboard.attention_items.access_decisions'),
                'hint' => __('dashboard.attention_items.access_decisions_hint'),
                'count' => $decisions,
                'url' => AccessReviewResource::getUrl(),
                'tone' => 'warning',
                'icon' => 'heroicon-o-user-group',
            ];
        }

        if ($can(NonHumanIdentity::class)) {
            $items[] = [
                'key' => 'machine_credentials',
                'label' => __('dashboard.attention_items.machine_credentials'),
                'hint' => __('dashboard.attention_items.machine_credentials_hint'),
                'count' => NonHumanIdentity::query()
                    ->whereIn('status', [
                        NonHumanIdentityStatus::RotationDue->value,
                        NonHumanIdentityStatus::Expired->value,
                    ])
                    ->count(),
                'url' => NonHumanIdentityResource::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-key',
            ];
        }

        if ($can(PrivacyRequest::class)) {
            $items[] = [
                'key' => 'privacy_overdue',
                'label' => __('dashboard.attention_items.privacy_overdue'),
                'hint' => __('dashboard.attention_items.privacy_overdue_hint'),
                'count' => PrivacyRequest::query()->where('status', PrivacyRequestStatus::Overdue->value)->count(),
                'url' => PrivacyRequestResource::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-clock',
            ];
        }

        if ($can(ExceptionRecord::class)) {
            $items[] = [
                'key' => 'exceptions_expiring',
                'label' => __('dashboard.attention_items.exceptions_expiring'),
                'hint' => __('dashboard.attention_items.exceptions_expiring_hint'),
                'count' => ExceptionRecord::query()
                    ->where('status', ExceptionStatus::Approved->value)
                    ->whereNotNull('expiration_date')
                    ->whereDate('expiration_date', '>=', today())
                    ->whereDate('expiration_date', '<=', today()->addDays(30))
                    ->count(),
                'url' => ExceptionResource::getUrl(),
                'tone' => 'warning',
                'icon' => 'heroicon-o-shield-exclamation',
            ];
        }

        if ($can(Risk::class)) {
            $items[] = [
                'key' => 'acceptances_expiring',
                'label' => __('dashboard.attention_items.acceptances_expiring'),
                'hint' => __('dashboard.attention_items.acceptances_expiring_hint'),
                'count' => Risk::query()->acceptanceExpiring()->count(),
                'url' => RiskResource::getUrl(),
                'tone' => 'warning',
                'icon' => 'heroicon-o-check-badge',
            ];
        }

        if ($can(SoftwareVulnerability::class)) {
            $items[] = [
                'key' => 'sbom_advisories',
                'label' => __('dashboard.attention_items.sbom_advisories'),
                'hint' => __('dashboard.attention_items.sbom_advisories_hint'),
                'count' => SoftwareVulnerability::query()->where('status', 'open')->count(),
                'url' => SbomDocumentResource::getUrl(),
                'tone' => 'danger',
                'icon' => 'heroicon-o-shield-exclamation',
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array{title: string, details: string, status: mixed, due_at: mixed, url: string}>
     */
    private function todoItems(User $user): array
    {
        return DB::table('data_request_responses as response')
            ->join('data_requests as request', 'request.id', '=', 'response.data_request_id')
            ->leftJoin('audits as audit', 'audit.id', '=', 'request.audit_id')
            ->where('response.requestee_id', $user->getKey())
            ->whereIn('response.status', ['Pending', 'in_progress'])
            ->orderBy('response.due_at')
            ->limit(4)
            ->get([
                'response.id',
                'response.status',
                'response.due_at',
                'request.details',
                'audit.title as audit_title',
            ])
            ->map(fn ($row): array => [
                'title' => (string) ($row->audit_title ?? __('widgets.todo.heading')),
                'details' => Str::limit(trim(strip_tags((string) ($row->details ?? ''))), 90),
                'status' => $row->status,
                'due_at' => $row->due_at !== null ? CarbonImmutable::parse((string) $row->due_at) : null,
                'url' => route('filament.app.resources.data-request-responses.edit', (int) $row->id),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, Finding>
     */
    private function recentFindings(): array
    {
        return Finding::query()
            ->open()
            ->with(['control:id,code', 'owner:id,name'])
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')
            ->latest('id')
            ->limit(5)
            ->get()
            ->all();
    }

    /**
     * @return array<int, Audit>
     */
    private function recentAudits(): array
    {
        $audits = Audit::query()->latest('updated_at')->limit(5)->get();
        $managerIds = $audits->pluck('manager_id')->filter()->all();
        $managers = User::query()->withTrashed()->whereIn('id', $managerIds)->get()->keyBy('id');

        $audits->each(function (Audit $audit) use ($managers): void {
            $audit->setRelation('manager', $managers->get($audit->manager_id));
        });

        return $audits->all();
    }

    private function firstName(User $user): string
    {
        $name = trim((string) $user->name);

        return $name === '' ? 'there' : Str::of($name)->before(' ')->toString();
    }
}
