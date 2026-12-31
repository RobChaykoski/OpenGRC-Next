<?php

use App\Http\Controllers\API\AccessDecisionController;
use App\Http\Controllers\API\AgentUpdateJobController;
use App\Http\Controllers\API\ApplicationController;
use App\Http\Controllers\API\AssetController;
use App\Http\Controllers\API\AssetPostureController;
use App\Http\Controllers\API\AuditController;
use App\Http\Controllers\API\AuditItemController;
use App\Http\Controllers\API\ChecklistController;
use App\Http\Controllers\API\ChecklistTemplateController;
use App\Http\Controllers\API\ControlController;
use App\Http\Controllers\API\DataRequestController;
use App\Http\Controllers\API\DataRequestResponseController;
use App\Http\Controllers\API\EndpointAgentController;
use App\Http\Controllers\API\EndpointAgentEnrollmentController;
use App\Http\Controllers\API\EndpointCredentialController;
use App\Http\Controllers\API\EndpointDeviceController;
use App\Http\Controllers\API\EndpointUpdateJobController;
use App\Http\Controllers\API\EvidenceIngestionController;
use App\Http\Controllers\API\EvidenceStreamController;
use App\Http\Controllers\API\FileAttachmentController;
use App\Http\Controllers\API\ImplementationController;
use App\Http\Controllers\API\OpenBaoAuditController;
use App\Http\Controllers\API\PolicyController;
use App\Http\Controllers\API\ProgramController;
use App\Http\Controllers\API\RiskController;
use App\Http\Controllers\API\SecretCheckoutController;
use App\Http\Controllers\API\StandardController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\VendorController;
use App\Http\Middleware\EnsureAccessDecisionScope;
use App\Http\Middleware\EnsureAssetPostureScope;
use App\Http\Middleware\EnsureEndpointAgentCredential;
use App\Http\Middleware\EnsureEvidenceWriteScope;
use App\Http\Middleware\EnsureOpenBaoAuditScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'opengrc',
]));

Route::middleware(['auth:sanctum', 'access.rules'])->get('/user', function (Request $request) {
    return $request->user();
});

// First-party endpoint agent: enrollment uses a one-time token, then every
// route authenticates a device-bound, expiring, revocable credential with
// proof-of-possession renewal (ADR 0077). Browser sessions are not accepted.
Route::post('/v1/agent/enroll', [EndpointAgentEnrollmentController::class, 'enroll'])
    ->middleware('throttle:10,1')
    ->name('agent.enroll');

Route::middleware(EnsureEndpointAgentCredential::class.':agent.credentials.renew')->group(function (): void {
    Route::post('/v1/agent/credentials/challenge', [EndpointCredentialController::class, 'challenge'])
        ->name('agent.credentials.challenge');
    Route::post('/v1/agent/credentials/renew', [EndpointCredentialController::class, 'renew'])
        ->name('agent.credentials.renew');
});

Route::middleware(EnsureEndpointAgentCredential::class.':evidence.write')->group(function (): void {
    Route::post('/v1/agent/evidence', [EvidenceIngestionController::class, 'store'])
        ->name('agent.evidence.store');
});

Route::middleware(EnsureEndpointAgentCredential::class.':agent.policy.read')->group(function (): void {
    Route::get('/v1/agent/policy', [EndpointAgentController::class, 'policy'])
        ->name('agent.policy.show');
});

Route::middleware(EnsureEndpointAgentCredential::class.':agent.update.read')->group(function (): void {
    Route::get('/v1/agent/update-jobs', [AgentUpdateJobController::class, 'index'])
        ->name('agent.update-jobs.index');
});
Route::middleware(EnsureEndpointAgentCredential::class.':agent.update.execute')->group(function (): void {
    Route::post('/v1/agent/update-jobs/{job}/claim', [AgentUpdateJobController::class, 'claim'])
        ->name('agent.update-jobs.claim');
});
Route::middleware(EnsureEndpointAgentCredential::class.':agent.update.result')->group(function (): void {
    Route::post('/v1/agent/update-jobs/{job}/result', [AgentUpdateJobController::class, 'result'])
        ->name('agent.update-jobs.result');
});

Route::middleware(['auth:sanctum', 'access.rules'])->group(function () {

    // RESTful API Resources with full CRUD operations
    Route::apiResource('users', UserController::class);
    Route::apiResource('standards', StandardController::class);
    Route::apiResource('controls', ControlController::class);
    Route::apiResource('implementations', ImplementationController::class);
    Route::apiResource('audits', AuditController::class);
    Route::apiResource('audit-items', AuditItemController::class);
    Route::apiResource('programs', ProgramController::class);
    Route::apiResource('risks', RiskController::class);
    Route::apiResource('vendors', VendorController::class);
    Route::apiResource('applications', ApplicationController::class);
    Route::apiResource('assets', AssetController::class);
    Route::apiResource('policies', PolicyController::class);
    Route::apiResource('data-requests', DataRequestController::class);
    Route::apiResource('data-request-responses', DataRequestResponseController::class);
    Route::apiResource('file-attachments', FileAttachmentController::class);
    Route::apiResource('checklists', ChecklistController::class);
    Route::apiResource('checklist-templates', ChecklistTemplateController::class);

    // Discovery evidence from OpenDLP-NG (hash verified, append-only)
    Route::post('/v1/evidence', [EvidenceIngestionController::class, 'store'])
        ->middleware(EnsureEvidenceWriteScope::class);

    // Operator endpoints for device enrollment tokens, inventory and device
    // revocation (ADR 0077). Agent-facing routes use device credentials below.
    Route::get('/v1/endpoint-devices', [EndpointDeviceController::class, 'index'])
        ->name('endpoint-devices.index');
    Route::post('/v1/endpoint-devices/enrollment-tokens', [EndpointDeviceController::class, 'storeEnrollmentToken'])
        ->name('endpoint-devices.enrollment-tokens.store');
    Route::post('/v1/endpoint-devices/{device}/revoke', [EndpointDeviceController::class, 'revoke'])
        ->name('endpoint-devices.revoke');

    // Structured endpoint update jobs: operators request, a different approver
    // approves; agents claim approved in-window jobs and report metadata only.
    Route::get('/v1/endpoint-update-jobs', [EndpointUpdateJobController::class, 'index'])
        ->name('endpoint-update-jobs.index');
    Route::post('/v1/endpoint-update-jobs', [EndpointUpdateJobController::class, 'store'])
        ->name('endpoint-update-jobs.store');
    Route::post('/v1/endpoint-update-jobs/{job}/approve', [EndpointUpdateJobController::class, 'approve'])
        ->name('endpoint-update-jobs.approve');
    Route::post('/v1/endpoint-update-jobs/{job}/reject', [EndpointUpdateJobController::class, 'reject'])
        ->name('endpoint-update-jobs.reject');

    // Time-sensitive evidence pushed by a signed producer (ADR 0054). Off by
    // default; enabling it is a deliberate configuration change.
    Route::post('/v1/evidence/stream', [EvidenceStreamController::class, 'store'])
        ->middleware(EnsureEvidenceWriteScope::class)
        ->name('evidence.stream.store');

    // Runtime access decision for an enforcement point (ADR 0051). Scoped,
    // client-bound token; the answer is honoured, and no answer means deny.
    Route::post('/v1/access/decisions', [AccessDecisionController::class, 'store'])
        ->middleware(EnsureAccessDecisionScope::class)
        ->name('access.decisions.store');

    // Metadata-only OpenBao KV audit events from the CT111 audit shipper.
    Route::post('/v1/openbao/audit-events', [OpenBaoAuditController::class, 'store'])
        ->middleware(EnsureOpenBaoAuditScope::class)
        ->name('openbao.audit.store');

    // Checksum-verified device backup and rotation posture.
    Route::post('/v1/assets/{asset}/posture', [AssetPostureController::class, 'store'])
        ->middleware(EnsureAssetPostureScope::class)
        ->name('assets.posture.store');

    // Approved manual secret checkout: issues a one-use short-lived OpenBao
    // read token for the requester; never returns the secret value.
    Route::post('/v1/secret-checkouts/{secretCheckout}/claim', [SecretCheckoutController::class, 'claim'])
        ->name('secret-checkouts.claim');

    // Checklist approval
    Route::post('/checklists/{id}/approve', [ChecklistController::class, 'approve']);

    // Restore soft-deleted resources
    Route::post('/users/{id}/restore', [UserController::class, 'restore']);
    Route::post('/standards/{id}/restore', [StandardController::class, 'restore']);
    Route::post('/controls/{id}/restore', [ControlController::class, 'restore']);
    Route::post('/implementations/{id}/restore', [ImplementationController::class, 'restore']);
    Route::post('/audits/{id}/restore', [AuditController::class, 'restore']);
    Route::post('/audit-items/{id}/restore', [AuditItemController::class, 'restore']);
    Route::post('/programs/{id}/restore', [ProgramController::class, 'restore']);
    Route::post('/risks/{id}/restore', [RiskController::class, 'restore']);
    Route::post('/vendors/{id}/restore', [VendorController::class, 'restore']);
    Route::post('/applications/{id}/restore', [ApplicationController::class, 'restore']);
    Route::post('/assets/{id}/restore', [AssetController::class, 'restore']);
    Route::post('/policies/{id}/restore', [PolicyController::class, 'restore']);

});
