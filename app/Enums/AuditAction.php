<?php

namespace App\Enums;

/**
 * Names of audited events. Later slices add more cases.
 */
enum AuditAction: string
{
    case LoginSuccess = 'auth.login.success';
    case LoginFailed = 'auth.login.failed';
    case AccountLocked = 'auth.account.locked';
    case RateLimited = 'auth.rate_limited';
    case Logout = 'auth.logout';
    case PasswordReset = 'auth.password.reset';
    // MFA-1
    case MfaEnrolled = 'mfa.enrolled';
    case MfaRecoveryRegenerated = 'mfa.recovery_regenerated';
    case MfaChallengeFailed = 'mfa.challenge_failed';
    case MfaRecoveryUsed = 'mfa.recovery_code_used';
    case MfaResetByAdmin = 'mfa.reset_by_admin';
    // Kyle, 2026-12-14: emailed sign-in codes (never the code itself).
    case MfaCodeSent = 'mfa.code_sent';
    case MfaCodeVerified = 'mfa.code_verified';
    case MfaCodeFailed = 'mfa.code_failed';
    case MfaCodeLocked = 'mfa.code_expired_attempts';

    // Case workflow
    case CaseTransitioned = 'case.transitioned';
    case CaseCreated = 'case.created';
    case CaseDraftSaved = 'case.draft_saved'; // no longer written (Kyle, 2026-12-16); old rows keep the name
    case CaseDraftRowsDiscarded = 'case.draft_rows_discarded';
    case CaseDraftFieldsDiscarded = 'case.draft_fields_discarded';
    case CasePrinted = 'case.printed'; // 2026-11-24: the printable request form was opened (audience only) // 2026-11-23: fields the type hides, cleared at submit (names only)
    case CaseLetterExported = 'case.letter_exported'; // 2026-11-24: the request letter PDF was downloaded (audience and draft flag only)
    case DraftDeleted = 'draft.deleted'; // LIST-1: a vendor erased its own DRAFT (CaseEraser)
    case DraftTypeChanged = 'draft.type_changed'; // no longer written (Kyle, 2026-12-16); old rows keep the name
    case CaseReferenceAssigned = 'case.reference_assigned';
    case CaseAssignedToPool = 'case.assigned_to_pool';
    case CaseAssignmentCompleted = 'case.assignment_completed';
    case CaseAssignmentCreated = 'case.assignment_created';
    case CaseHardcopyReceived = 'case.hardcopy_received';
    case CaseHardcopyReversed = 'case.hardcopy_reversed';
    case CaseHardcopyNotReceived = 'case.hardcopy_not_received'; // Kyle, 2026-12-10: the CMO answered No
    case CaseForwardedForReview = 'case.forwarded_for_review';
    case CaseTechnicalReviewRecorded = 'case.technical_review_recorded';
    case CaseFundingRecorded = 'case.funding_recorded';
    case CaseFilePrepared = 'case.file_prepared';
    case CaseSentToLegal = 'case.sent_to_legal';
    case CaseLegalDecision = 'case.legal_decision';
    case CasePsDecision = 'case.ps_decision';
    case CaseRoutedOnward = 'case.routed_onward';
    case CaseLetterIssued = 'case.letter_issued';
    case CaseClosed = 'case.closed';
    case CaseAssignmentCancelled = 'case.assignment_cancelled'; // TERMINAL-1: the case was withdrawn or rejected
    case CaseRetracted = 'case.retracted'; // Kyle, 2026-12-04: the vendor took a submitted request back to edit
    case CasePrioritySet = 'case.priority_set'; // Kyle, 2026-12-08: the CMO set Critical, Vital or Essential (old and new values only)
    // Kyle, 2026-12-10: a letter or vendor query sent now or in 24 hours (ids, dates and flags only, never the text).
    case CaseSendQueued = 'case.send_queued';
    case CaseSendDelivered = 'case.send_delivered';
    case CaseSendCancelled = 'case.send_cancelled';
    case CaseSendFailed = 'case.send_failed';
    case CaseResubmitted = 'case.resubmitted'; // Kyle, 2026-12-04: a retracted request was submitted again

    // OVERNIGHT-2 (D2): query loops. Ids, counts and fixed codes only, never the message text.
    case QueryRaised = 'query.raised';
    case QueryMessagePosted = 'query.message_posted';
    case QueryForwarded = 'query.forwarded';
    case QueryClosed = 'query.closed';
    case QueryCancelled = 'query.cancelled'; // TERMINAL-1: the case was withdrawn or rejected

    // FIX-2 (1): a vendor email had nobody eligible to receive it. Case id and event code only, never an address.
    case NotificationNoRecipient = 'notification.no_recipient';

    // Documents
    case DocumentValidationRejected = 'document.validation_rejected';
    case DocumentUploadReceived = 'document.upload_received';
    case DocumentSuperseded = 'document.superseded';
    case DocumentScanClean = 'document.scan_clean';
    case DocumentReleased = 'document.released';
    case DocumentScanInfected = 'document.scan_infected';
    case DocumentScanError = 'document.scan_error';
    case DocumentRescanQueued = 'document.rescan_queued';
    case DocumentWithdrawn = 'document.withdrawn';
    case DocumentDownloaded = 'document.downloaded';

    // Accounts and organisations (console, and Admin > Users from ADMIN-1). Ids and fixed codes only.
    case UserCreated = 'user.created';
    case UserRoleChanged = 'user.role_changed';
    case UserDetailsChanged = 'user.details_changed'; // Backlog, 2026-11-25: job title / division (flags only)
    case UserDisabled = 'user.disabled';
    case UserEnabled = 'user.enabled';
    case UserActivationResent = 'user.activation_resent';
    case UserActivated = 'user.activated'; // IT-ADMIN: the person used their activation link
    case UserSwitchStarted = 'user.switch_started'; // Kyle, 2026-12-13: the ICT Super Admin began acting as another user
    case UserSwitchEnded = 'user.switch_ended'; // ... and went back to their own account
    case TestAccountsCreated = 'test_accounts.created'; // Kyle, 2026-12-14: test accounts made (non-live servers only)
    case TestAccountsDeleted = 'test_accounts.deleted'; // ... and deleted with everything they made
    case UserErased = 'user.erased'; // Kyle, 2026-12-14: Delete Permanently (AccountEraser); counts only
    case UserAdminGranted = 'user.admin_granted'; // IT-ADMIN: system_admin given from the command line (the only way)

    // IT-ADMIN: security and operations signals (audit viewer, IT health page). Route names, class names and ids only.
    case AccessDenied = 'access.denied'; // a signed-in user was refused (403, or 404 for the admin console and case area)
    case MailSendFailed = 'mail.send_failed';
    case LogViewed = 'log.viewed'; // the audit log was viewed (once per filter change, capped)
    // Kyle, 2026-12-16: application failures. Class names, the route name and the method only (ApplicationFailures).
    case AppError = 'app.error'; // a page or action ended in an unexpected error
    // Speed stage 3 (Kyle, 2026-12-16): route name, method and times only (SlowRequests).
    case AppSlow = 'app.slow'; // a page took too long, or one of its database queries did
    case JobFailed = 'job.failed'; // a background job failed for good (a failed email is mail.send_failed)
    case JobRetried = 'job.retried'; // a failed queue job was pushed back onto its queue (jobs.retry)
    case OrganisationCreated = 'organisation.created';
}
