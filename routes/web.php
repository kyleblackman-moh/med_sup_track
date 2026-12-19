<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Controllers\Admin\ActAsController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\FailedJobController;
use App\Http\Controllers\Admin\MfaResetController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\TestAccountController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserSwitchController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Auth\EmailCodeController;
use App\Http\Controllers\CaseQueryController;
use App\Http\Controllers\CaseSendController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\GrantedLetterController;
use App\Http\Controllers\HardcopyLookupController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\QueryAttachmentController;
use App\Http\Controllers\QueryInboxController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RequestLetterController;
use App\Http\Controllers\Security\MfaController;
use App\Http\Controllers\SendQueueController;
use App\Http\Controllers\StaffCaseActionController;
use App\Http\Controllers\StaffCaseController;
use App\Http\Controllers\SubmitRequestController;
use App\Http\Controllers\VendorHistoryController;
use App\Models\ProcurementCase;
use App\Queries\QueryAccess;
use App\Support\LandingPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// No public home page: guests go to sign in, signed-in users to their landing page.
Route::get('/', function (Request $request) {
    return $request->user()
        ? redirect(LandingPage::for($request->user()))
        : redirect()->route('login');
})->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

// NOTIF-2: the bell. The signed-in user's own notifications only; another user's id is 404.
Route::middleware(['auth'])
    ->prefix('notifications')
    ->name('notifications.')
    ->controller(NotificationController::class)
    ->group(function () {
        // NOTIF-3: "View all" is an Inertia page; the header dropdown reads latest (JSON).
        Route::get('/', 'index')->middleware('throttle:60,1')->name('index');
        Route::get('latest', 'latest')->middleware('throttle:60,1')->name('latest');
        Route::get('unread-count', 'unreadCount')->middleware('throttle:120,1')->name('unread-count');
        Route::post('read-all', 'readAll')->middleware('throttle:30,1')->name('read-all');
        Route::post('{notification}/read', 'read')->whereUuid('notification')->middleware('throttle:60,1')->name('read');
    });

// QUERIES-1: the queries waiting on the signed-in user (vendors and staff).
// Every row is found through QueryAccess; each link authorises itself again.
Route::middleware(['auth', 'case.area']) // IT-ADMIN: 404 without case work
    ->get('queries', QueryInboxController::class)
    ->middleware('throttle:60,1')
    ->name('queries.index');

// Kyle, 2026-12-11: Applications in Queue, what the CMO chose to send and has not gone yet.
// 403 without the permission; Cancel is cases.send.cancel, which authorises itself.
Route::middleware(['auth', 'case.area', 'can:viewStaffCases,'.ProcurementCase::class, 'can:'.Permission::LetterIssue->value])
    ->get('queue', SendQueueController::class)
    ->middleware('throttle:60,1')
    ->name('queue.index');

// ANALYTICS: charts and tracking for the CMO's office and the PS office only
// (case.view_all). Everyone else, vendors included, gets 403.
Route::middleware(['auth', 'case.area', 'can:viewStaffCases,'.ProcurementCase::class, 'can:'.Permission::CaseViewAll->value, 'can:'.Permission::AnalyticsView->value])
    ->get('analytics', AnalyticsController::class)
    ->name('analytics');

// Kyle, 2026-11-29: the File Tracking page is gone (each case keeps Where Is The File).

// Kyle, 2026-12-11: Non Objection Granted Letter, the vendor's own applications that have their letter (read only).
Route::middleware(['auth', 'case.area', 'can:'.Permission::CaseSubmit->value])
    ->get('letters', GrantedLetterController::class)
    ->middleware('throttle:60,1')
    ->name('letters.index');

// Kyle, 2026-12-16: History, the vendor's own actions, notifications and completed applications (read only).
Route::middleware(['auth', 'case.area', 'can:'.Permission::CaseSubmit->value])
    ->get('history', VendorHistoryController::class)
    ->middleware('throttle:60,1')
    ->name('history.index');

// Vendor requests. Hidden or missing cases are 404 (ProcurementCase's global
// scope applies to route model binding).
Route::middleware(['auth', 'case.area', 'can:'.Permission::CaseSubmit->value])
    ->prefix('requests')
    ->name('requests.')
    ->controller(RequestController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        // V2-1b: New request posts here and lands on the new draft's form; there is
        // no create page (GET /requests/create is 404: no case has that id).
        Route::post('/', 'store')->middleware('throttle:create-request')->name('store'); // SEC-1 (RateLimits)
        // Kyle, 2026-12-04: retract the chosen application (before the {procurementCase} routes).
        Route::post('retract', 'retract')->middleware(['can:'.Permission::CaseRetractOwn->value, 'throttle:10,1'])->name('retract');
        Route::get('{procurementCase}', 'show')->name('show');
        Route::get('{procurementCase}/edit', 'edit')->name('edit');
        // OVERNIGHT-3 (A1): Review as its own page; Submit Request posts to requests.submit.
        Route::get('{procurementCase}/review', 'review')->name('review');
        Route::put('{procurementCase}', 'update')->middleware('throttle:30,1')->name('update');
        // V2-1: change a DRAFT's request type (one of the five).
        Route::put('{procurementCase}/type', 'changeType')->middleware('throttle:30,1')->name('type');
        // LIST-1: delete a DRAFT. A repeat of a delete that already happened is answered gracefully.
        Route::delete('{procurementCase}', 'destroy')->middleware('throttle:20,1')->name('destroy')
            ->missing(fn (Request $request) => RequestController::missingDraft($request));
        Route::get('{procurementCase}/receipt', 'receipt')->name('receipt');
        // 2026-11-24: the printable form (any status, own organisation; others 404 through the scope).
        Route::get('{procurementCase}/print', 'print')->middleware('throttle:30,1')->name('print');
        // 2026-11-24: the request letter PDF (own organisation, any status; a draft is watermarked).
        Route::get('{procurementCase}/letter.pdf', [RequestLetterController::class, 'vendor'])->middleware('throttle:30,1')->name('letter');
        // Kyle, 2026-12-14: Export, the application form only (ready drafts only). A PDF for now (Kyle, 2026-12-15).
        Route::get('{procurementCase}/export', [RequestLetterController::class, 'exportForm'])->middleware('throttle:30,1')->name('export');
        // TERMINAL-1 (T15V): the vendor withdraws its own request, once the non-objection is granted or its letter issued.
        Route::post('{procurementCase}/withdraw', 'withdraw')->middleware('throttle:10,1')->name('withdraw');
        Route::post('{procurementCase}/submit', SubmitRequestController::class)
            ->middleware('throttle:10,1')->name('submit');
        // OVERNIGHT-2 (D3): the vendor's text reply to a query from the Ministry.
        Route::post('{procurementCase}/queries/{query}/messages', [CaseQueryController::class, 'vendorReply'])
            ->middleware('throttle:20,1')->name('queries.reply');
        // Kyle, 2026-12-16: a file sent with a query message the vendor can see.
        Route::get('{procurementCase}/queries/{query}/attachments/{document}', [QueryAttachmentController::class, 'vendor'])
            ->middleware('throttle:60,1')->name('queries.attachment');
    });

// Request documents. {document} is bound through the case (scopeBindings), so a
// document of another case is 404; hidden cases and documents are 404 as well.
Route::middleware(['auth', 'case.area', 'can:'.Permission::CaseSubmit->value])
    ->controller(DocumentController::class)
    ->group(function () {
        Route::scopeBindings()->group(function () {
            Route::post('requests/{procurementCase}/documents', 'store')
                ->middleware('throttle:uploads')->name('requests.documents.store'); // F1: one request per file; SEC-1 (RateLimits)
            Route::post('requests/{procurementCase}/documents/{document}/withdraw', 'withdraw')
                ->middleware('throttle:30,1')->name('requests.documents.withdraw');
        });

        Route::get('documents/{document}/download', 'download')
            ->middleware('throttle:60,1')->name('documents.download');
    });

// Kyle, 2026-12-09: the drug-name address key or a bare id (ProcurementCase::idFromUrlKey).
Route::bind('queryCase', fn (string $value) => QueryAccess::caseForQueryWork(ProcurementCase::idFromUrlKey($value), request()->user()) ?? abort(404));

// Staff case pages (slice 9a), read-only. 403 without CasePolicy::viewStaffCases;
// hidden and DRAFT cases are 404 through the global scope on route model binding.
Route::middleware(['auth', 'case.area', 'can:viewStaffCases,'.ProcurementCase::class])
    ->prefix('cases')
    ->name('cases.')
    ->controller(StaffCaseController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('can:'.Permission::CasesList->value)->name('index'); // 2026-11-24
        // HARDCOPY-1: the dashboard's "Hardcopy received" box (exact reference, cases the user can see).
        Route::get('hardcopy-lookup', HardcopyLookupController::class)->middleware('throttle:60,1')->name('hardcopy-lookup');
        // WORKFLOW-2 (R3): {queryCase} also opens the page (query-only) for an officer named on a forward; anyone else is 404.
        Route::get('{queryCase}', 'show')->name('show');
        Route::get('{procurementCase}/documents/{document}/download', 'download')
            ->scopeBindings()->middleware('throttle:60,1')->name('documents.download');
        // Kyle, 2026-12-09: view a document in the browser before downloading it.
        Route::get('{procurementCase}/documents/{document}/view', 'view')
            ->scopeBindings()->middleware('throttle:60,1')->name('documents.view');
        // 2026-11-24: the printable form, for anyone who can view the case (hidden and DRAFT: 404).
        Route::get('{procurementCase}/print', 'print')->middleware('throttle:30,1')->name('print');
        // 2026-11-24: the request letter PDF, for anyone who can view the case (hidden and DRAFT: 404).
        Route::get('{procurementCase}/letter.pdf', [RequestLetterController::class, 'staff'])->middleware('throttle:30,1')->name('letter');
        // Kyle, 2026-12-08: the letter as submitted before a retraction (History viewers only).
        Route::get('{procurementCase}/retractions/{snapshot}/copy.pdf', 'retractionCopy')->whereNumber('snapshot')->middleware('throttle:30,1')->name('retraction-copy');

        // Slice 9b actions. 20 a minute per user.
        Route::controller(StaffCaseActionController::class)->middleware('throttle:20,1')->group(function () {
            Route::post('{procurementCase}/forward-for-review', 'forwardForReview')->name('forward');
            Route::post('{procurementCase}/technical-review', 'technicalReview')->name('technical');
            Route::post('{procurementCase}/funding', 'funding')->name('funding');
            // Kyle, 2026-12-03 (Group D): intake is automatic on submit, and "Create File
            // Number" replaces Mark Ready for File and Prepare File (one step).
            Route::post('{procurementCase}/prepare-file', 'prepareFile')->name('prepare');
            Route::post('{procurementCase}/send-to-legal', 'sendToLegal')->name('legal.send');
            Route::post('{procurementCase}/legal-decision', 'legalDecision')->name('legal.decide');
            Route::post('{procurementCase}/ps-decision', 'psDecision')->name('ps.decide');
            Route::post('{procurementCase}/route-onward', 'routeOnward')->name('route.onward');
            Route::post('{procurementCase}/issue-letter', 'issueLetter')->name('letter.issue');
            Route::post('{procurementCase}/close', 'closeCase')->name('close');
            // TERMINAL-1: T15 (withdraw) and T16 (final reject). Both irreversible.
            Route::post('{procurementCase}/withdraw', 'withdraw')->name('withdraw');
            Route::post('{procurementCase}/reject-final', 'rejectFinal')->name('reject-final');
            Route::post('{procurementCase}/hardcopy', 'markHardcopy')->name('hardcopy.store');
            // Kyle, 2026-12-08: Critical, Vital or Essential (the CMO only).
            Route::post('{procurementCase}/priority', 'setPriority')->name('priority');
            Route::post('{procurementCase}/hardcopy/reverse', 'reverseHardcopy')->name('hardcopy.reverse');
        });

        // Kyle, 2026-12-10 (Vendor, CMO, Vendor): the hardcopy answer and scan, and the letter or query sent now or in 24 hours.
        Route::controller(CaseSendController::class)->group(function () {
            Route::middleware('throttle:20,1')->group(function () {
                Route::post('{procurementCase}/hardcopy/not-received', 'hardcopyNo')->name('hardcopy.no');
                Route::post('{procurementCase}/send/query', 'query')->name('send.query');
                Route::post('{procurementCase}/send/{send}/cancel', 'cancel')->name('send.cancel');
            });
            Route::middleware('throttle:uploads')->group(function () {
                Route::post('{procurementCase}/hardcopy/scan', 'hardcopyScan')->name('hardcopy.scan');
                Route::post('{procurementCase}/send/letter', 'letter')->name('send.letter');
            });
        });

        // OVERNIGHT-2 (D2): query loops. An unknown or invisible query or message is 404.
        // WORKFLOW-2: {queryCase} also reaches an officer the CMO named on a forward
        // (QueryAccess::caseForQueryWork); anyone else still gets 404, as with {procurementCase}.
        Route::controller(CaseQueryController::class)->middleware('throttle:20,1')->group(function () {
            Route::post('{procurementCase}/queries', 'store')->name('queries.store');
            Route::post('{queryCase}/queries/{query}/messages', 'reply')->name('queries.reply');
            Route::post('{queryCase}/queries/{query}/messages/{message}/forward', 'forward')->name('queries.forward');
            Route::post('{queryCase}/queries/{query}/close', 'close')->name('queries.close');
        });
        // Kyle, 2026-12-16: a file sent with a query message (whoever can see the message; {queryCase} as for a reply).
        Route::get('{queryCase}/queries/{query}/attachments/{document}', [QueryAttachmentController::class, 'staff'])
            ->middleware('throttle:60,1')->name('queries.attachment');
    });

// IT-ADMIN: creating an account sits outside the console so the CMO can invite
// vendor users (users.invite_vendor). Anyone who may create neither kind of
// account gets 404 (UserController). Password confirmed in the last 15 minutes.
Route::middleware(['auth', 'admin.confirm'])
    ->prefix('admin/users')
    ->name('admin.users.')
    ->controller(UserController::class)
    ->group(function () {
        Route::get('create', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
    });

// IT-ADMIN: the IT Admin console. 404 without admin.access (EnsureAdminConsole);
// inside it, each action checks its own permission (403) and a missing user is 404.
Route::middleware(['auth', 'admin.console'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::prefix('users')->name('users.')->controller(UserController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            // Kyle, 2026-12-14: delete several accounts (non-live servers only; AccountEraser).
            Route::delete('/', 'destroyMany')->middleware(['admin.confirm', 'throttle:20,1'])->name('destroy-many');
            Route::get('{user}', 'show')->whereNumber('user')->middleware('admin.confirm')->name('show');
            Route::middleware(['admin.confirm', 'throttle:20,1'])->where(['user' => '[0-9]+'])->group(function () {
                Route::put('{user}/role', 'updateRole')->name('role');
                Route::put('{user}/details', 'updateDetails')->name('details'); // Backlog, 2026-11-25
                Route::post('{user}/disable', 'disable')->name('disable');
                Route::post('{user}/enable', 'enable')->name('enable');
                Route::post('{user}/activation', 'resendActivation')->middleware('throttle:activation')->name('activation'); // SEC-1
                // Kyle, 2026-12-13: act as this user (ICT Super Admin, users.switch).
                Route::post('{user}/switch', [UserSwitchController::class, 'store'])->name('switch');
                // Kyle, 2026-12-14: Delete Permanently (non-live servers only; AccountEraser).
                Route::delete('{user}', 'destroy')->name('destroy');
            });
        });

        // Kyle, 2026-12-03: Roles & Permissions (read-only; same access as the Users list).
        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        // Kyle, 2026-12-14: the Act As page (users.switch; the controller checks).
        Route::get('act-as', [ActAsController::class, 'index'])->name('act-as.index');
        // Kyle, 2026-12-14: test accounts for every role (non-live servers only; TestAccounts::allowed).
        Route::middleware(['admin.confirm', 'throttle:20,1'])->controller(TestAccountController::class)->group(function () {
            Route::post('roles/test-accounts', 'store')->name('roles.test-accounts.store');
            Route::post('users/test-account', 'storeOne')->name('users.test-account.store');
            Route::delete('roles/test-accounts', 'destroy')->name('roles.test-accounts.destroy');
        });
        // Kyle, 2026-12-15: Create & Act As, one role's test account (non-live servers only).
        Route::post('act-as/{role}', [ActAsController::class, 'createAndSwitch'])
            ->whereIn('role', array_map(fn (Role $r) => $r->value, Role::cases()))
            ->middleware(['admin.confirm', 'throttle:20,1'])->name('act-as.create');

        // IT-ADMIN Part 3: the IT health page (the console home) and failed queue jobs.
        Route::middleware('admin.console:'.Permission::SystemHealthView->value)->group(function () {
            Route::get('/', SystemHealthController::class)->name('dashboard');
            Route::get('jobs', [FailedJobController::class, 'index'])->name('jobs.index');
            Route::post('jobs/{uuid}/retry', [FailedJobController::class, 'retry'])
                ->whereUuid('uuid')->middleware(['admin.confirm', 'throttle:20,1'])->name('jobs.retry');
        });

        // IT-ADMIN Part 2: the audit log (read-only; GET only, nothing else exists).
        Route::controller(AuditLogController::class)->prefix('audit')->name('audit.')->middleware('throttle:60,1')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{auditLog}', 'show')->whereNumber('auditLog')->name('show');
        });
    });

// Kyle, 2026-12-13: back from acting as another user. Outside the console:
// the user being acted as usually has no console access. 404 when no switch is active.
Route::middleware(['auth', 'throttle:20,1'])->delete('switch', [UserSwitchController::class, 'destroy'])->name('switch.leave');

// IT-ADMIN Part 2: the audit log outside the admin console (audit.view, ICT only since Kyle, 2026-12-07; 404 otherwise).
Route::middleware(['auth', 'throttle:60,1'])
    ->prefix('audit')
    ->name('audit.')
    ->controller(AuditLogController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{auditLog}', 'show')->whereNumber('auditLog')->name('show');
    });

// MFA-1: enrolment and Security settings (no recovery codes since 2026-12-14). EnsureMfaEnrolled lets
// security.mfa.* through for a user who has not enrolled yet.
Route::middleware(['auth'])->controller(MfaController::class)->group(function () {
    Route::get('security/mfa/setup', 'setup')->name('security.mfa.setup');
    Route::post('security/mfa/confirm', 'confirm')->middleware('throttle:10,1')->name('security.mfa.confirm');
    Route::get('settings/security', 'edit')->name('security.edit');
});

// Kyle, 2026-12-14: the emailed-code step after the password (everyone but the ICT Super Admin).
Route::middleware('guest')->controller(EmailCodeController::class)->group(function () {
    Route::post('login/verify/email', 'store')->middleware('throttle:two-factor')->name('login.email-code.store');
    Route::post('login/verify/email/resend', 'resend')->middleware('throttle:10,1')->name('login.email-code.resend');
});

// MFA-1: Fortify's own two-factor management endpoints (enable, confirm,
// disable, QR, secret, recovery codes) are refused: users never disable or
// replace their MFA themselves; enrolment is /security/mfa. Registered after
// Fortify's routes, so these replace them. The login challenge stays Fortify's.
Route::middleware(['auth'])->group(function () {
    $refuse = fn () => abort(403, 'Multi-factor authentication is managed under Security.');
    Route::post('user/two-factor-authentication', $refuse);
    Route::delete('user/two-factor-authentication', $refuse);
    Route::post('user/confirmed-two-factor-authentication', $refuse);
    Route::get('user/two-factor-qr-code', $refuse);
    Route::get('user/two-factor-secret-key', $refuse);
    Route::get('user/two-factor-recovery-codes', $refuse);
    Route::post('user/two-factor-recovery-codes', $refuse);
});

// MFA-1: an administrator (or the CMO, for vendor users) resets a user's MFA. MfaReset authorises.
// IT-ADMIN: password confirmed in the last 15 minutes.
Route::middleware(['auth', 'admin.confirm', 'throttle:20,1'])
    ->post('admin/users/{user}/mfa-reset', MfaResetController::class)
    ->whereNumber('user')->name('admin.users.mfa-reset');

// The short-lived signed link issued by documents.download and cases.documents.download.
Route::get('documents/{document}/file', [DocumentController::class, 'file'])
    ->middleware(['auth', 'case.area', 'signed'])->name('documents.file');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
