<?php

use App\Http\Controllers\AiTemplateController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientLogoController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ContentUploadController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentImportController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\ImportTransformationController;
use App\Http\Controllers\ImportWizardController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\KanbanColumnController;
use App\Http\Controllers\MeetingTranscriptController;
use App\Http\Controllers\Mobile\LoginController;
use App\Http\Controllers\Mobile\NoteController;
use App\Http\Controllers\Mobile\RecordController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationDropboxController;
use App\Http\Controllers\OrganizationDropboxFoldersController;
use App\Http\Controllers\OrganizationLoginController;
use App\Http\Controllers\OrganizationLogoController;
use App\Http\Controllers\OrganizationPdfBrandingController;
use App\Http\Controllers\OrganizationRegistrationController;
use App\Http\Controllers\OrganizationSetupController;
use App\Http\Controllers\OrganizationSlackChannelsController;
use App\Http\Controllers\OrganizationSlackController;
use App\Http\Controllers\OrganizationTranscriptConnectionsController;
use App\Http\Controllers\OrgDocumentController;
use App\Http\Controllers\OrgDocumentImportController;
use App\Http\Controllers\PendingImportController;
use App\Http\Controllers\ProcessingStatusController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectFavoriteController;
use App\Http\Controllers\ProjectLogoController;
use App\Http\Controllers\RecordingCaptureController;
use App\Http\Controllers\RecordingRecoveryController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskEmailController;
use App\Http\Controllers\TaskListImportController;
use App\Http\Controllers\TusUploadController;
use App\Http\Controllers\UserController;
use App\Services\Logging\RecordSaveLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;

Route::get('/invite/{token}', [InvitationController::class, 'accept'])
    ->name('invite');

// Hit by app.ts's Inertia `resolve` callback when a code-split page chunk fails to fetch (the
// deploy that built the tab's own bundle has since been superseded and the old chunk file is
// gone) — deliberately not behind `auth`, since the app might have logged the user out by the
// time this fires, and exempted from CSRF in bootstrap/app.php for the same reason: a stale
// tab's CSRF token can't be trusted to still be valid either. No longer logged server-side
// (was debug-only noise); the endpoint still 204s so the client's fetch doesn't error.
Route::post('/client-logs/stale-asset', function () {
    return response()->noContent();
})->middleware('throttle:20,1')->name('client-logs.stale-asset');

// Diagnostic for the "New Task"/"New Document" button silently doing nothing — see
// useKanbanState.ts's openCreateSheet. Should never fire after that fix; kept so a recurrence
// (or a different path into the same blocked state) shows up in the logs instead of just
// looking like the button did nothing again.
Route::post('/client-logs/create-sheet-blocked', function (Request $request) {
    Log::warning('Create sheet blocked by stale selectedDocumentId', [
        'user_id' => auth()->id(),
        'selected_document_id' => $request->input('selected_document_id'),
        'project_id' => $request->input('project_id'),
        'page_url' => $request->input('page_url'),
        'user_agent' => $request->userAgent(),
    ]);

    return response()->noContent();
})->middleware(['auth', 'throttle:20,1'])->name('client-logs.create-sheet-blocked');

// The browser's own account of a save that didn't work (see saveDocument() in saveDocument.ts) —
// the failures the server can never log itself, because the request never reached it (network
// down, cancelled, session expired and redirected to login). Like stale-asset above it isn't behind
// `auth` or CSRF: an expired session is one of the things being reported.
Route::post('/client-logs/record-save', function (Request $request, RecordSaveLogger $log) {
    $reportedSaveId = $request->input('save_id');

    $log->warning('client-reported: '.Str::limit((string) $request->input('event', 'unknown'), 40, ''), array_filter([
        'save_id' => is_string($reportedSaveId) ? Str::limit($reportedSaveId, 64, '') : null,
    ]) + [
        'report' => $log->describeInput(Arr::wrap($request->input('data', []))),
        'client' => $request->only(['method', 'url', 'status', 'code', 'message', 'duration_ms', 'online', 'queued_saves', 'attempt', 'page_url', 'client_version']),
        'user_agent' => $request->userAgent(),
        'ip' => $request->ip(),
    ]);

    return response()->noContent();
})->middleware('throttle:60,1')->name('client-logs.record-save');

Route::get('/login/{organization}', [OrganizationLoginController::class, 'create'])
    ->name('organization.login');
Route::post('/login/{organization}', [OrganizationLoginController::class, 'store'])
    ->name('organization.login.store');

Route::get('/register/{organization}', [OrganizationRegistrationController::class, 'create'])
    ->name('organization.register');
Route::post('/register/{organization}', [OrganizationRegistrationController::class, 'store'])
    ->name('organization.register.store');

Route::get('/', function (Request $request) {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    // The marketing site has no way to log in — on the local Herd domain specifically,
    // send guests straight to the login form instead. Every other host (production,
    // staging, etc.) keeps redirecting to the marketing site.
    return $request->getHost() === 'projector.test'
        ? redirect()->route('login')
        : redirect()->away('https://project-console.com/', 301);
})->name('home');

Route::post('/log-connection-issue', function (Request $request) {
    Log::warning('Frontend WebSocket Issue Detected', [
        'user_id' => auth()->id(),
        'state' => $request->input('state'),
        'last_error' => $request->input('error'),
        'user_agent' => $request->userAgent(),
    ]);

    return response()->json(['status' => 'logged']);
})->middleware(['auth', 'throttle:60,1']);

// Shared reconciliation check for every client-side AI-processing poller (useProcessingReconciler.ts)
// — one org-wide "what's still processing" lookup that useAiProcessing.ts, useDocumentForm.ts,
// and StatusMeetings/Index.vue each diff their own tracked ids against, replacing what used to
// be a separate router.reload() poll per page/composable.
Route::get('/processing-status', [ProcessingStatusController::class, 'index'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('processing-status');

// Hit by useDocumentEditor's uploadFile() whenever a content-upload request fails (network
// error, server error, validation rejection, etc.) — the client is often the only place that
// ever sees the real response, since a hard rejection at the production web server/PHP layer
// (e.g. a file over its own upload cap) can happen before Laravel's own app-level logging
// would ever run.
Route::post('/log-upload-error', function (Request $request) {
    Log::error('Content upload failed', [
        'user_id' => auth()->id(),
        'project_id' => $request->input('project_id'),
        'file_name' => $request->input('file_name'),
        'file_size' => $request->input('file_size'),
        'file_type' => $request->input('file_type'),
        'status' => $request->input('status'),
        'message' => $request->input('message'),
        'user_agent' => $request->userAgent(),
    ]);

    return response()->json(['status' => 'logged']);
})->middleware(['auth', 'throttle:60,1']);

// Hit by the idle-session-timeout modal's "Stay Logged In" action — merely being an
// authenticated request is enough to refresh the session's last-activity timestamp via the
// framework's own session middleware, so this needs no body beyond that.
Route::post('/session/keep-alive', function () {
    return response()->noContent();
})->middleware(['auth', 'throttle:30,1'])->name('session.keep-alive');

/**
 * Access Pending:
 * A fallback page for users who are logged in but not yet assigned
 * to an organization or lack a global role.
 */
Route::get('access-pending', function () {
    return Inertia::render('Dashboard/AccessPending');
})->middleware(['auth'])->name('dashboard.pending');

Route::middleware(['auth'])->group(function () {
    Route::get('/organization/setup', [OrganizationSetupController::class, 'create'])->name('organization.setup');
    Route::post('/organization/setup', [OrganizationSetupController::class, 'store'])->name('organization.setup.store');

    /**
     * 1. Management & Admin Area
     * We allow both Global Super Admins and Organization Admins here.
     * Note: Use the pipe '|' to allow multiple roles in Spatie's middleware.
     */
    Route::post('/organizations/{organization}/users', [OrganizationController::class, 'addUser'])
        ->name('organizations.users.store');

    // Must be reachable regardless of role — by the time this runs, the session's current
    // user is the impersonated target (not the admin who started it), not necessarily a
    // super-admin.
    Route::delete('/impersonate', [ImpersonationController::class, 'destroy'])
        ->name('impersonate.destroy');

    Route::middleware(['role:super-admin'])->group(function () {
        Route::post('/faq', [FaqController::class, 'store'])->name('faq.store');
        Route::put('/faq/{faq}', [FaqController::class, 'update'])->name('faq.update');
        Route::delete('/faq/{faq}', [FaqController::class, 'destroy'])->name('faq.destroy');
        Route::get('/users/list', [UserController::class, 'list'])
            ->name('users.list');
        Route::post('/users/{user}/promote', [UserController::class, 'promote'])
            ->name('users.promote');
        Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'store'])
            ->name('users.impersonate');
        Route::get('/bug-reports', [BugReportController::class, 'index'])
            ->name('bug-reports.index');
        Route::patch('/bug-reports/{bugReport}', [BugReportController::class, 'update'])
            ->name('bug-reports.update');
        Route::get('/admin/organizations', [OrganizationController::class, 'adminIndex'])
            ->name('admin.organizations.index');
        Route::patch('/admin/organizations/{organization}/tier', [OrganizationController::class, 'updateTier'])
            ->name('admin.organizations.update-tier');
    });

    Route::get('/bug-reports/create', [BugReportController::class, 'create'])
        ->name('bug-reports.create');
    Route::post('/bug-reports', [BugReportController::class, 'store'])
        ->name('bug-reports.store');

    Route::middleware(['org-role:org-admin'])->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');

        Route::resource('roles', RoleController::class);
        Route::delete('/roles/{role}/users/{user}', [RoleController::class, 'unassignUser'])
            ->name('roles.users.destroy');

        Route::resource('transformation-library', AiTemplateController::class)
            ->parameters(['transformation-library' => 'aiTemplate']);
        Route::post('/transformation-library/{aiTemplate}/duplicate', [AiTemplateController::class, 'duplicate'])
            ->name('transformation-library.duplicate');
        Route::put('/transformation-library/{aiTemplate}/availability', [AiTemplateController::class, 'updateAvailability'])
            ->name('transformation-library.availability');
        Route::post('/transformation-library/generate-prompts', [AiTemplateController::class, 'generatePrompts'])
            ->middleware('throttle:20,1')
            ->name('transformation-library.generate-prompts');
        Route::get('/import-transformations', [ImportTransformationController::class, 'index'])
            ->name('import-transformations.index');
        Route::resource('tasks', TaskController::class);
    });

    // Main Entry Point
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // The cross-project board of every task, reached from the sidebar's "All Tasks" link —
    // /dashboard itself returns to the last project page viewed (see DashboardController::index()).
    Route::get('/dashboard/all', [DashboardController::class, 'all'])->name('dashboard.all');

    // Demo of dashboard redesign "option 2" — not linked from navigation, see DashboardController::demo().
    Route::get('/dashboard2', [DashboardController::class, 'demo'])->name('dashboard.demo');

    // Organizations are accessible to any org member; policy handles per-action authorization.
    Route::resource('organizations', OrganizationController::class);
    Route::post('/organizations/{organization}/logo', [OrganizationLogoController::class, 'store'])
        ->name('organizations.logo.store');
    Route::delete('/organizations/{organization}/logo', [OrganizationLogoController::class, 'destroy'])
        ->name('organizations.logo.destroy');
    Route::post('/organizations/{organization}/pdf-branding/{type}', [OrganizationPdfBrandingController::class, 'store'])
        ->whereIn('type', ['header', 'footer'])
        ->name('organizations.pdf-branding.store');
    Route::delete('/organizations/{organization}/pdf-branding/{type}', [OrganizationPdfBrandingController::class, 'destroy'])
        ->whereIn('type', ['header', 'footer'])
        ->name('organizations.pdf-branding.destroy');
    Route::post('/organizations/{organization}/invite', [InvitationController::class, 'store'])
        ->name('organizations.invite');
    Route::put('/organizations/{organization}/invitations/{invitation}', [InvitationController::class, 'update'])
        ->name('organizations.invitations.update');
    Route::delete('/organizations/{organization}/invitations/{invitation}', [InvitationController::class, 'destroy'])
        ->name('organizations.invitations.destroy');
    Route::post('/organizations/{organization}/invitations/{invitation}/resend', [InvitationController::class, 'resend'])
        ->name('organizations.invitations.resend');

    // Status Meetings (org-level, org resolved from cookie/query like Organizations)
    Route::get('/status-meetings', [OrgDocumentController::class, 'index'])
        ->name('status-meetings.index');

    // Import Wizard (project-level, org resolved from cookie/query like Projects/Index)
    Route::get('/import', [ImportWizardController::class, 'index'])
        ->name('import.index');
    Route::get('/import/pending/{pendingImport}', [PendingImportController::class, 'show'])
        ->name('import.pending.show');
    Route::delete('/import/pending/{pendingImport}', [PendingImportController::class, 'destroy'])
        ->name('import.pending.destroy');

    // Org Documents (status meetings CRUD, nested under org for authorization)
    Route::post('/organizations/{organization}/import-recording', [OrgDocumentController::class, 'importFromRecording'])
        ->name('organizations.import-recording');
    Route::post('/organizations/{organization}/dismiss-recording', [OrgDocumentController::class, 'dismissRecording'])
        ->name('organizations.dismiss-recording');
    Route::get('/organizations/{organization}/google-picker-token', [OrgDocumentImportController::class, 'googlePickerToken'])
        ->name('organizations.google-picker-token');
    Route::post('/organizations/{organization}/import-google-doc', [OrgDocumentImportController::class, 'importGoogleDoc'])
        ->middleware('throttle:20,1')
        ->name('organizations.import-google-doc');
    Route::post('/organizations/{organization}/import-file', [OrgDocumentImportController::class, 'importFile'])
        ->middleware('throttle:20,1')
        ->name('organizations.import-file');

    // Slack integration (org-level, unlike Google which is per-user under settings/integrations).
    // The callback is deliberately NOT under /organizations/{organization}/... like its
    // siblings — Slack requires an exact, pre-registered redirect_uri with no room for a
    // per-organization segment, so it has to be one fixed URL shared by every organization
    // (see OrganizationSlackController::connect()'s docblock).
    Route::get('/organizations/{organization}/slack/connect', [OrganizationSlackController::class, 'connect'])
        ->name('organizations.slack.connect');
    Route::get('/organizations/slack/callback', [OrganizationSlackController::class, 'callback'])
        ->name('organizations.slack.callback');
    Route::delete('/organizations/{organization}/slack', [OrganizationSlackController::class, 'disconnect'])
        ->name('organizations.slack.disconnect');
    Route::post('/organizations/{organization}/slack/channels', [OrganizationSlackChannelsController::class, 'store'])
        ->name('organizations.slack.channels.store');
    Route::delete('/organizations/{organization}/slack/channels/{binding}', [OrganizationSlackChannelsController::class, 'destroy'])
        ->name('organizations.slack.channels.destroy');

    // Mirrors the Slack block immediately above — same reason the callback isn't nested under
    // /organizations/{organization}/... (see OrganizationDropboxController::connect()'s docblock).
    Route::get('/organizations/{organization}/dropbox/connect', [OrganizationDropboxController::class, 'connect'])
        ->name('organizations.dropbox.connect');
    Route::get('/organizations/dropbox/callback', [OrganizationDropboxController::class, 'callback'])
        ->name('organizations.dropbox.callback');
    Route::delete('/organizations/{organization}/dropbox', [OrganizationDropboxController::class, 'disconnect'])
        ->name('organizations.dropbox.disconnect');
    Route::post('/organizations/{organization}/dropbox/folders', [OrganizationDropboxFoldersController::class, 'store'])
        ->name('organizations.dropbox.folders.store');
    Route::delete('/organizations/{organization}/dropbox/folders/{binding}', [OrganizationDropboxFoldersController::class, 'destroy'])
        ->name('organizations.dropbox.folders.destroy');

    // Meeting notetakers (Fathom, …) that push finished meetings into a project by webhook —
    // see TranscriptWebhookController for the public endpoint they post to.
    Route::post('/organizations/{organization}/transcript-connections', [OrganizationTranscriptConnectionsController::class, 'store'])
        ->name('organizations.transcript-connections.store');
    Route::delete('/organizations/{organization}/transcript-connections/{connection}', [OrganizationTranscriptConnectionsController::class, 'destroy'])
        ->name('organizations.transcript-connections.destroy');

    Route::prefix('organizations/{organization}/documents')->name('organizations.documents.')->group(function () {
        Route::get('/create', [OrgDocumentController::class, 'create'])->name('create');
        Route::post('/', [OrgDocumentController::class, 'store'])->name('store');
        Route::get('/{orgDocument}', [OrgDocumentController::class, 'show'])->name('show');
        Route::patch('/{orgDocument}', [OrgDocumentController::class, 'update'])->name('update');
        Route::delete('/{orgDocument}', [OrgDocumentController::class, 'destroy'])->name('destroy');
        Route::post('/{orgDocument}/import-recording', [OrgDocumentController::class, 'importRecording'])->name('import-recording');
        Route::post('/{orgDocument}/process-draft', [OrgDocumentController::class, 'processDraft'])->name('process-draft');
        Route::patch('/{orgDocument}/save-draft', [OrgDocumentController::class, 'saveDraft'])->name('save-draft');
        Route::post('/{orgDocument}/commit-draft', [OrgDocumentController::class, 'commitDraft'])->name('commit-draft');
        Route::get('/{orgDocument}/draft/{groupId}', [OrgDocumentController::class, 'showDraftGroup'])->name('draft.show');
        Route::post('/{orgDocument}/draft/{groupId}/commit', [OrgDocumentController::class, 'commitDraftGroup'])->name('draft.commit');
    });

    Route::post('/projects/evaluate-description', [ProjectController::class, 'evaluateDescription'])
        ->middleware('throttle:20,1')
        ->name('projects.evaluate-description');

    /**
     * 2. Client & Project Management
     * This uses your updated 'EnsureUserCanAccessClient' middleware (aliased as client.access)
     */
    // Logo routes use their own Gate::authorize — no client.access needed
    Route::post('/clients/{client}/logo', [ClientLogoController::class, 'store'])
        ->name('clients.logo.store');
    Route::delete('/clients/{client}/logo', [ClientLogoController::class, 'destroy'])
        ->name('clients.logo.destroy');
    Route::post('/projects/{project}/logo', [ProjectLogoController::class, 'store'])
        ->name('projects.logo.store');
    Route::delete('/projects/{project}/logo', [ProjectLogoController::class, 'destroy'])
        ->name('projects.logo.destroy');

    Route::middleware(['client.access'])->group(function () {
        Route::resource('clients', ClientController::class);
        Route::resource('comments', CommentController::class);
        Route::get('/projects/create', [ProjectController::class, 'create'])->name('projects.create');
        Route::resource('projects', ProjectController::class);

        Route::post('/projects/{project}/generate', [ProjectController::class, 'generate'])
            ->name('projects.generate');

        Route::patch('/projects/{project}/reactivate', [ProjectController::class, 'reactivate'])
            ->name('projects.reactivate');

        Route::post('/projects/{project}/favorite', [ProjectFavoriteController::class, 'store'])
            ->name('projects.favorite.store');
        Route::delete('/projects/{project}/favorite', [ProjectFavoriteController::class, 'destroy'])
            ->name('projects.favorite.destroy');

        // 3. Project Documents & Transcripts
        Route::prefix('projects/{project}')->name('projects.')->group(function () {
            Route::match(['get', 'post'], '/documents/search', [DocumentController::class, 'search'])
                ->middleware('throttle:30,1')
                ->name('documents.search');
            Route::post('/content-uploads', [ContentUploadController::class, 'store'])
                ->middleware('throttle:30,1')
                ->name('content-uploads.store');
            Route::post('/documents/{document}/reprocess', [DocumentController::class, 'reprocess'])
                ->middleware('throttle:10,1')
                ->name('documents.reprocess');
            Route::post('/documents/{document}/recording/retry', [RecordingRecoveryController::class, 'retry'])
                ->middleware('throttle:10,1')
                ->name('documents.recording.retry');
            Route::get('/documents/{document}/recording/download', [RecordingRecoveryController::class, 'download'])
                ->name('documents.recording.download');
            Route::post('/documents/{document}/transition', [DocumentController::class, 'transition'])
                ->middleware('throttle:10,1')
                ->name('documents.transition');
            Route::get('/documents/{document}/transition-options', [DocumentController::class, 'transitionOptions'])
                ->name('documents.transitionOptions');
            Route::get('/documents/{document}/record', [DocumentController::class, 'record'])
                ->name('documents.record');
            Route::get('/documents/{document}/links', [DocumentController::class, 'links'])
                ->name('documents.links');
            Route::patch('/documents/{document}/attributes', [DocumentController::class, 'updateAttributes'])
                ->name('documents.updateAttributes');
            Route::patch('/documents/{document}/move', [DocumentController::class, 'move'])
                ->name('documents.move');
            Route::get('/documents/{document}/export-pdf', [DocumentController::class, 'exportPdf'])
                ->name('documents.exportPdf');
            Route::get('/documents/{document}/export-word', [DocumentController::class, 'exportWord'])
                ->name('documents.exportWord');
            Route::get('/documents/{document}/export-google-doc', [DocumentController::class, 'exportGoogleDoc'])
                ->name('documents.exportGoogleDoc');

            Route::post('/task-emails', [TaskEmailController::class, 'createTask'])
                ->middleware('throttle:20,1')
                ->name('task-emails.store');
            Route::get('/documents/{document}/emails', [TaskEmailController::class, 'index'])
                ->name('documents.emails.index');
            Route::post('/documents/{document}/emails', [TaskEmailController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('documents.emails.store');
            Route::get('/documents/{document}/emails/{email}', [TaskEmailController::class, 'download'])
                ->whereNumber('email')
                ->name('documents.emails.download');
            Route::get('/documents/{document}/emails/{email}/attachments/{index}', [TaskEmailController::class, 'attachment'])
                ->whereNumber(['email', 'index'])
                ->name('documents.emails.attachment');

            Route::post('/task-lists/analyze', [TaskListImportController::class, 'analyze'])
                ->name('task-lists.analyze');
            Route::post('/task-lists', [TaskListImportController::class, 'store'])
                ->name('task-lists.store');

            Route::get('/import-wizard-context', [ImportWizardController::class, 'projectContext'])
                ->name('import-wizard-context');

            Route::post('/import-transformations/classify', [ImportTransformationController::class, 'classifySpreadsheet'])
                ->name('import-transformations.classify');
            Route::post('/import-transformations/apply', [ImportTransformationController::class, 'applySpreadsheet'])
                ->name('import-transformations.apply');
            Route::post('/import-transformations/classify-text', [ImportTransformationController::class, 'classifyText'])
                ->name('import-transformations.classify-text');
            Route::post('/import-transformations/apply-text', [ImportTransformationController::class, 'applyText'])
                ->name('import-transformations.apply-text');

            Route::get('/reports/tasks', [ReportController::class, 'projectTasks'])
                ->name('reports.tasks');
            Route::get('/reports/tasks/filters', [ReportController::class, 'taskFilterPreferences'])
                ->name('reports.tasks.filters');
            Route::put('/reports/tasks/filters', [ReportController::class, 'updateTaskFilterPreferences'])
                ->name('reports.tasks.filters.update');
            Route::delete('/reports/tasks/filters', [ReportController::class, 'destroyTaskFilterPreferences'])
                ->name('reports.tasks.filters.destroy');
            Route::get('/reports/tasks/export-pdf', [ReportController::class, 'exportTasksPdf'])
                ->name('reports.tasks.exportPdf');
            Route::get('/reports/tasks/export-word', [ReportController::class, 'exportTasksWord'])
                ->name('reports.tasks.exportWord');
            Route::get('/reports/tasks/export-excel', [ReportController::class, 'exportTasksExcel'])
                ->name('reports.tasks.exportExcel');
            Route::get('/reports/tasks/export-google-sheet', [ReportController::class, 'exportTasksGoogleSheet'])
                ->name('reports.tasks.exportGoogleSheet');
            Route::get('/reports/tasks/export-google-doc', [ReportController::class, 'exportTasksGoogleDoc'])
                ->name('reports.tasks.exportGoogleDoc');

            Route::get('/calendar/export-pdf', [ProjectController::class, 'exportCalendarPdf'])
                ->name('calendar.exportPdf');
            Route::get('/calendar/export-csv', [ProjectController::class, 'exportCalendarCsv'])
                ->name('calendar.exportCsv');
            Route::get('/calendar/export-excel', [ProjectController::class, 'exportCalendarExcel'])
                ->name('calendar.exportExcel');

            Route::resource('documents', DocumentController::class);

            Route::post('/kanban-columns', [KanbanColumnController::class, 'store'])
                ->name('kanban-columns.store');
            Route::patch('/kanban-columns/{kanbanColumn}', [KanbanColumnController::class, 'update'])
                ->name('kanban-columns.update');
            Route::delete('/kanban-columns/{kanbanColumn}', [KanbanColumnController::class, 'destroy'])
                ->name('kanban-columns.destroy');

            Route::get('/categories', [CategoryController::class, 'index'])
                ->name('categories.index');
            Route::post('/categories', [CategoryController::class, 'store'])
                ->name('categories.store');
            Route::patch('/categories/{category}', [CategoryController::class, 'update'])
                ->name('categories.update');
            Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
                ->name('categories.destroy');

            Route::get('/transcripts', [MeetingTranscriptController::class, 'index'])
                ->name('transcripts.index');
            Route::get('/transcripts/available', [MeetingTranscriptController::class, 'available'])
                ->name('transcripts.available');
            Route::post('/transcripts', [MeetingTranscriptController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('transcripts.store');
            Route::post('/transcripts/dismiss', [MeetingTranscriptController::class, 'destroy'])
                ->name('transcripts.destroy');
            Route::get('/transcripts/google-picker-token', [DocumentImportController::class, 'googlePickerToken'])
                ->name('transcripts.google-picker-token');
            Route::post('/transcripts/import-google-doc', [DocumentImportController::class, 'importGoogleDoc'])
                ->middleware('throttle:20,1')
                ->name('transcripts.import-google-doc');
            Route::post('/transcripts/import-file', [DocumentImportController::class, 'importFile'])
                ->middleware('throttle:20,1')
                ->name('transcripts.import-file');

            Route::post('/browser-recordings', [RecordingCaptureController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('browser-recordings.store');
            Route::get('/browser-recordings/{document}/status', [RecordingCaptureController::class, 'status'])
                ->name('browser-recordings.status');

            // Chunked/resumable browser capture (see TusUploadController) — a real recording
            // session hits create()/patch() far more often than the single-shot upload above
            // (once per ~20s interval, not once per whole recording), so this gets its own,
            // more generous throttle.
            Route::post('/browser-recordings/tus', [TusUploadController::class, 'create'])
                ->middleware('throttle:120,1')
                ->name('browser-recordings.tus.create');
            Route::post('/browser-recordings/tus/finish', [TusUploadController::class, 'finish'])
                ->middleware('throttle:120,1')
                ->name('browser-recordings.tus.finish');
            Route::post('/browser-recordings/tus/finish-upload', [TusUploadController::class, 'finishUpload'])
                ->middleware('throttle:20,1')
                ->name('browser-recordings.tus.finish-upload');
            Route::options('/browser-recordings/tus', [TusUploadController::class, 'preflight'])
                ->name('browser-recordings.tus.preflight');
            Route::match(['head'], '/browser-recordings/tus/{upload}', [TusUploadController::class, 'head'])
                ->name('browser-recordings.tus.head');
            Route::patch('/browser-recordings/tus/{upload}', [TusUploadController::class, 'patch'])
                ->middleware('throttle:120,1')
                ->name('browser-recordings.tus.chunk');
        });
    });
});

Route::get('/faq', [FaqController::class, 'index'])->name('faq.index');
Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

// Plain server-rendered Blade views, not Inertia/Vue — Google's OAuth homepage/privacy-policy
// compliance crawler doesn't execute JavaScript, so an Inertia page (real content only inside
// a JSON blob, hydrated client-side) reads as empty to it.
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/terms', 'terms')->name('terms');
Route::view('/about', 'about')->name('about');

/**
 * Mobile app page tree — purpose-built screens for the Capacitor-wrapped app (see
 * capacitor.config.ts), served as regular Inertia pages over the same session auth as the
 * web app. Login is a distinct screen but submits to Fortify's own POST /login; there's no
 * separate mobile auth mechanism.
 */
Route::get('/app/login', [LoginController::class, 'create'])
    ->name('mobile.login');

Route::middleware(['auth'])->prefix('app')->name('mobile.')->group(function () {
    Route::get('/', [App\Http\Controllers\Mobile\DashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/record', [RecordController::class, 'index'])
        ->name('record.index');

    Route::get('/organizations', [App\Http\Controllers\Mobile\OrganizationController::class, 'index'])
        ->name('organizations.index');
    Route::post('/organizations', [App\Http\Controllers\Mobile\OrganizationController::class, 'store'])
        ->name('organizations.store');

    Route::middleware(['client.access'])->group(function () {
        Route::get('/projects/{project}', [App\Http\Controllers\Mobile\ProjectController::class, 'show'])
            ->name('projects.show');
        Route::get('/projects/{project}/notes/{document}', [NoteController::class, 'show'])
            ->name('notes.show');
        Route::get('/projects/{project}/documents/{document}', [App\Http\Controllers\Mobile\DocumentController::class, 'show'])
            ->name('documents.show');
        Route::get('/record/{project}', [RecordController::class, 'show'])
            ->name('record.show');
        Route::post('/record/{project}', [RecordController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('record.store');
        Route::get('/record/{project}/status/{document}', [RecordController::class, 'status'])
            ->name('record.status');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/slack.php';
require __DIR__.'/teams.php';
require __DIR__.'/dropbox.php';
require __DIR__.'/resend.php';
require __DIR__.'/demo.php';
