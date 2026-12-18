<?php

use App\Http\Controllers\ApplicantController;
use App\Http\Controllers\ApplyLimitsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\IdentityReadinessController;
use App\Http\Controllers\InternalModeBAgentDecideController;
use App\Http\Controllers\InternalModeBBlockerClassifyController;
use App\Http\Controllers\InternalModeBConfirmController;
use App\Http\Controllers\InternalModeBContextController;
use App\Http\Controllers\InternalModeBFormMapController;
use App\Http\Controllers\InternalModeBSceneController;
use App\Http\Controllers\InternalModeBStaffSessionExtendController;
use App\Http\Controllers\InternalModeBStaffSessionReleaseController;
use App\Http\Controllers\InternalModeBStepNavController;
use App\Http\Controllers\InternalModeBUnexpectedControlsController;
use App\Http\Controllers\ListingImportController;
use App\Http\Controllers\StaffListingController;
use App\Http\Controllers\StaffListingScrapeController;
use App\Http\Controllers\MailboxController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileCvController;
use App\Http\Controllers\ProfileParseController;
use App\Http\Controllers\ProfilePrioritiesController;
use App\Http\Controllers\SiteIdentityController;
use App\Http\Controllers\StaffAiHealthController;
use App\Http\Controllers\StaffAiReadinessController;
use App\Http\Controllers\StaffApplicationController;
use App\Http\Controllers\StaffApplicationDocsController;
use App\Http\Controllers\StaffApplyStaffSessionController;
use App\Http\Controllers\StaffBlockEventController;
use App\Http\Controllers\StaffBreakGlassController;
use App\Http\Controllers\StaffIdentityReadinessController;
use App\Http\Controllers\StaffIndustryController;
use App\Http\Controllers\StaffMailboxController;
use App\Http\Controllers\StaffMatchController;
use App\Http\Controllers\StaffOpsReportController;
use App\Http\Controllers\StaffPrioritiesController;
use App\Http\Controllers\StaffProfileController;
use App\Http\Controllers\StaffSiteIdentityController;
use App\Http\Controllers\StaffSubIndustryController;
use App\Http\Controllers\StaffAdminAlertController;
use App\Http\Controllers\StaffUserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('signup', [AuthController::class, 'signup']);
    Route::post('login', [AuthController::class, 'login']);

    Route::middleware('mode_b_worker')->prefix('internal/mode-b')->group(function () {
        Route::get('applications/{application}', [InternalModeBContextController::class, 'show']);
        Route::get('applications/{application}/artifacts/{kind}', [InternalModeBContextController::class, 'artifact'])
            ->whereIn('kind', ['cv', 'cover', 'passport', 'language_cert', 'education_cert', 'photo']);
        Route::post('step-nav', InternalModeBStepNavController::class);
        Route::post('form-map', InternalModeBFormMapController::class);
        Route::post('unexpected-controls', InternalModeBUnexpectedControlsController::class);
        Route::post('confirm', InternalModeBConfirmController::class);
        Route::post('blocker-classify', InternalModeBBlockerClassifyController::class);
        Route::post('scene', InternalModeBSceneController::class);
        Route::post('agent-decide', InternalModeBAgentDecideController::class);
        Route::post('staff-sessions/release', InternalModeBStaffSessionReleaseController::class);
        Route::post('staff-sessions/extend', InternalModeBStaffSessionExtendController::class);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('staff-users', [StaffUserController::class, 'store'])->middleware('admin');

        Route::get('profile', [ProfileController::class, 'show']);
        Route::put('profile', [ProfileController::class, 'update']);
        Route::post('profile/cv', [ProfileCvController::class, 'store']);
        Route::post('profile/parse', [ProfileParseController::class, 'store'])->middleware('user');
        Route::get('profile/priorities', [ProfilePrioritiesController::class, 'show'])->middleware('user');
        Route::put('profile/priorities', [ProfilePrioritiesController::class, 'update'])->middleware('user');

        // Candidate self-provision is disabled for GMX v1 (Admin attaches credentials).
        Route::post('mailbox', [MailboxController::class, 'store'])->middleware('user');
        Route::get('mailbox', [MailboxController::class, 'show'])->middleware('user');

        Route::post('site-identities', [SiteIdentityController::class, 'store'])->middleware('user');
        Route::get('site-identities', [SiteIdentityController::class, 'index'])->middleware('user');

        Route::get('identity/readiness', [IdentityReadinessController::class, 'show'])->middleware('user');
        Route::put('identity/readiness', [IdentityReadinessController::class, 'rejectPut'])->middleware('user');

        // Plan 32 / P0-14 — human-like apply limits (null layers = configured=false).
        Route::get('apply-limits', [ApplyLimitsController::class, 'show']);

        Route::get('listings', [StaffListingController::class, 'index'])->middleware('staff');
        Route::get('listings/scrape-status', [StaffListingScrapeController::class, 'status'])->middleware('staff');
        Route::post('listings/scrape', [StaffListingScrapeController::class, 'store'])->middleware('staff');
        Route::get('listings/{listing}', [StaffListingController::class, 'show'])->middleware('staff');
        Route::put('listings/{listing}/apply-url', [StaffListingController::class, 'updateApplyUrl'])->middleware('staff');
        Route::post('listings/import', [ListingImportController::class, 'store'])->middleware('admin');

        Route::get('applicants', [ApplicantController::class, 'index'])->middleware('staff');
        Route::post('applicants', [ApplicantController::class, 'store'])->middleware('admin');
        Route::get('applicants/{user}', [ApplicantController::class, 'show'])->middleware('staff');
        Route::delete('applicants/{user}', [ApplicantController::class, 'destroy'])->middleware('staff');

        Route::get('users/{user}/profile', [StaffProfileController::class, 'show'])->middleware('staff');
        Route::put('users/{user}/profile', [StaffProfileController::class, 'update'])->middleware('staff');
        Route::get('users/{user}/profile/priorities', [StaffPrioritiesController::class, 'show'])->middleware('staff');
        Route::put('users/{user}/profile/priorities', [StaffPrioritiesController::class, 'update'])->middleware('staff');
        Route::post('users/{user}/profile/cv', [StaffProfileController::class, 'storeCv'])->middleware('staff');
        Route::get('users/{user}/profile/cv/text', [StaffProfileController::class, 'showCvText'])->middleware('staff');
        Route::put('users/{user}/profile/cv/text', [StaffProfileController::class, 'updateCvText'])->middleware('staff');
        Route::get('users/{user}/profile/cv/preview', [StaffProfileController::class, 'previewCv'])->middleware('staff');
        Route::post('users/{user}/profile/parse', [StaffProfileController::class, 'parse'])->middleware('staff');
        Route::post('users/{user}/profile/documents', [StaffProfileController::class, 'storeDocument'])->middleware('staff');
        Route::get('users/{user}/profile/documents/{kind}', [StaffProfileController::class, 'downloadDocument'])->middleware('staff');
        Route::post('users/{user}/profile/analyze-documents', [StaffProfileController::class, 'analyzeDocuments'])->middleware('staff');
        Route::get('ai/readiness', [StaffAiReadinessController::class, 'show'])->middleware('staff');
        Route::get('ai/health', [StaffAiHealthController::class, 'show'])->middleware('staff');
        Route::post('users/{user}/profile/approvals', [StaffProfileController::class, 'approve'])->middleware('staff');
        Route::get('users/{user}/mailbox', [StaffMailboxController::class, 'show'])->middleware('staff');
        Route::put('users/{user}/mailbox/credentials', [StaffMailboxController::class, 'updateCredentials'])->middleware('admin');
        Route::post('users/{user}/mailbox/sync', [StaffMailboxController::class, 'sync'])->middleware('staff');
        Route::get('users/{user}/mailbox/messages', [StaffMailboxController::class, 'messages'])->middleware('staff');
        Route::get('users/{user}/mailbox/messages/{message}', [StaffMailboxController::class, 'showMessage'])->middleware('staff');
        Route::get('users/{user}/mailbox/messages/{message}/attachments/{attachment}', [StaffMailboxController::class, 'downloadAttachment'])->middleware('staff');
        Route::post('users/{user}/mailbox/messages/{message}/reply', [StaffMailboxController::class, 'reply'])->middleware('staff');
        Route::get('users/{user}/site-identities', [StaffSiteIdentityController::class, 'index'])->middleware('staff');
        Route::post('users/{user}/site-identities', [StaffSiteIdentityController::class, 'store'])->middleware('admin');
        Route::get('users/{user}/identity/readiness', [StaffIdentityReadinessController::class, 'show'])->middleware('staff');

        Route::get('matches', [StaffMatchController::class, 'index'])->middleware('staff');
        Route::post('matches/assign', [StaffMatchController::class, 'assign'])->middleware('staff');
        Route::post('matches/queue-selected', [StaffMatchController::class, 'queueSelected'])->middleware('staff');
        Route::post('matches/{match}/force-queue', [StaffMatchController::class, 'forceQueue'])->middleware('staff');
        Route::post('matches/{match}/not-a-fit', [StaffMatchController::class, 'notAFit'])->middleware('staff');
        Route::post('matches/{match}/approve-review', [StaffMatchController::class, 'approveReview'])->middleware('staff');

        Route::get('applications', [StaffApplicationController::class, 'index'])->middleware('staff');
        Route::post('applications/bulk-retry-apply', [StaffApplicationController::class, 'bulkRetryApply'])
            ->middleware('staff');
        Route::get('applications/{application}', [StaffApplicationController::class, 'show'])->middleware('staff');
        Route::get('applications/{application}/docs/sends', [StaffApplicationDocsController::class, 'listSends'])
            ->middleware('staff');
        Route::get('applications/{application}/docs/sends/{send}/docs/{kind}', [StaffApplicationDocsController::class, 'downloadSend'])
            ->whereIn('kind', ['cv', 'cover'])
            ->middleware('staff');
        Route::get('applications/{application}/docs/{kind}', [StaffApplicationDocsController::class, 'download'])
            ->whereIn('kind', ['cv', 'cover'])
            ->middleware('staff');
        Route::get('applications/{application}/docs/{kind}/text', [StaffApplicationDocsController::class, 'showText'])
            ->whereIn('kind', ['cv', 'cover'])
            ->middleware('staff');
        Route::put('applications/{application}/docs/{kind}/text', [StaffApplicationDocsController::class, 'updateText'])
            ->whereIn('kind', ['cv', 'cover'])
            ->middleware('staff');
        Route::post('applications/{application}/docs/generate', [StaffApplicationDocsController::class, 'generate'])
            ->middleware('staff');
        Route::post('applications/{application}/retry-apply', [StaffApplicationController::class, 'retryApply'])
            ->middleware('staff');
        Route::post('applications/{application}/manual-complete', [StaffApplicationController::class, 'manualComplete'])
            ->middleware('staff');

        Route::get('staff-sessions/{staffSession}', [StaffApplyStaffSessionController::class, 'show'])
            ->middleware('staff');
        Route::post('staff-sessions/{staffSession}/claim', [StaffApplyStaffSessionController::class, 'claim'])
            ->middleware('staff');
        Route::post('staff-sessions/{staffSession}/resume', [StaffApplyStaffSessionController::class, 'resume'])
            ->middleware('staff');
        Route::post('staff-sessions/{staffSession}/abandon', [StaffApplyStaffSessionController::class, 'abandon'])
            ->middleware('staff');
        Route::post('staff-sessions/{staffSession}/extend', [StaffApplyStaffSessionController::class, 'extend'])
            ->middleware('staff');
        Route::post('staff-sessions/{staffSession}/live-health', [StaffApplyStaffSessionController::class, 'liveHealth'])
            ->middleware('staff');

        Route::get('ops/reports', [StaffOpsReportController::class, 'show'])->middleware('staff');
        Route::get('ops/blocks', [StaffBlockEventController::class, 'index'])->middleware('staff');
        Route::get('ops/alerts', [StaffAdminAlertController::class, 'index'])->middleware('staff');
        Route::post('ops/alerts/read-all', [StaffAdminAlertController::class, 'markAllRead'])->middleware('staff');
        Route::post('ops/alerts/{adminAlert}/read', [StaffAdminAlertController::class, 'markRead'])->middleware('staff');
        Route::post('site-identities/{siteIdentity}/break-glass', [StaffBreakGlassController::class, 'store'])
            ->middleware('staff');

        Route::get('industries', [StaffIndustryController::class, 'index'])->middleware('staff');
        Route::post('industries', [StaffIndustryController::class, 'store'])->middleware('staff');
        Route::put('industries/{industry}', [StaffIndustryController::class, 'update'])->middleware('staff');
        Route::post('industries/{industry}/archive', [StaffIndustryController::class, 'archive'])->middleware('staff');
        Route::post('industries/{industry}/unarchive', [StaffIndustryController::class, 'unarchive'])->middleware('staff');

        Route::post('industries/{industry}/sub-industries', [StaffSubIndustryController::class, 'store'])
            ->middleware('staff');
        Route::put('sub-industries/{subIndustry}', [StaffSubIndustryController::class, 'update'])
            ->middleware('staff');
        Route::post('sub-industries/{subIndustry}/archive', [StaffSubIndustryController::class, 'archive'])
            ->middleware('staff');
        Route::post('sub-industries/{subIndustry}/unarchive', [StaffSubIndustryController::class, 'unarchive'])
            ->middleware('staff');
    });
});
