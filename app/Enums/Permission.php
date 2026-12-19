<?php

namespace App\Enums;

/**
 * Single source of truth for permission names.
 *
 * Server code checks these (e.g. $user->can(Permission::QueryForward->value)),
 * never role names.
 */
enum Permission: string
{
    // Case access
    case CaseViewAll = 'case.view_all';
    case CaseViewAssigned = 'case.view_assigned';
    case CaseSubmit = 'case.submit';
    case CaseHistoryView = 'case.history.view';

    // Assignment (administrative; deliberately outside the case.* namespace)
    case AssignmentReassign = 'assignment.reassign';

    // Documents
    case DocumentUpload = 'document.upload';
    case DocumentDownload = 'document.download';

    // Workflow actions
    case HardcopyConfirm = 'hardcopy.confirm';
    case CaseIntake = 'case.intake';                 // T2: SUBMITTED -> CMO_INTAKE
    case CaseRouteToReview = 'case.route_to_review'; // T3: CMO_INTAKE -> IN_REVIEW
    case CaseWithdraw = 'case.withdraw';             // T15 (staff): SUBMITTED|CMO_INTAKE|IN_REVIEW -> WITHDRAWN
    case CaseWithdrawOwn = 'case.withdraw_own';      // T15V (vendor, own org): any submitted step, up to LETTER_ISSUED -> WITHDRAWN
    case CaseRetractOwn = 'case.retract_own';        // T18/T19 (vendor, own org): retract a submitted request, then re-submit it (Kyle, 2026-12-04)
    case CaseSetPriority = 'case.set_priority';      // Kyle, 2026-12-08: Critical, Vital or Essential (the CMO only)
    case CaseRejectFinal = 'case.reject_final';      // T16: WITH_PS|RETURNED_TO_CMO -> REJECTED_FINAL (behind workflow.final_reject_enabled)
    case TechnicalConsider = 'technical.consider';
    case FundingConfirm = 'funding.confirm';
    case FilePrepare = 'file.prepare';
    case LegalConfirm = 'legal.confirm';
    case NonObjectionGrant = 'nonobjection.grant';
    case LetterIssue = 'letter.issue';

    // Queries
    case QueryRaiseToVendor = 'query.raise_to_vendor';
    case QueryForward = 'query.forward';

    // Administration and oversight (IT-ADMIN: the IT Admin console)
    case AdminAccess = 'admin.access';              // the /admin console exists for you (404 otherwise)
    case UsersView = 'users.view';                  // Admin > Users list and detail
    case UsersCreate = 'users.create';              // create a staff account (never system_admin: CLI only)
    case UsersInviteVendor = 'users.invite_vendor'; // invite a user into a vendor organisation
    case UsersUpdateRole = 'users.update_role';
    case UsersDisable = 'users.disable';            // disable and re-enable
    case UsersMfaReset = 'users.mfa.reset';         // MFA-1: needs admin.access too; ICT Super Admin only (Kyle, 2026-12-03)
    case UsersGrantAdmin = 'users.grant_admin';     // give or remove the ICT Super Admin role from the UI (Kyle, 2026-12-03)
    case MfaAuthenticator = 'mfa.authenticator';    // sign in with an authenticator app, not an emailed code (Kyle, 2026-12-14; ICT Super Admin only)
    case UsersSwitch = 'users.switch';              // act as another user, with a way back (Kyle, 2026-12-13; ICT Super Admin only)
    case AuditView = 'audit.view';
    case SystemHealthView = 'system.health.view';
    case JobsRetry = 'jobs.retry';
    case ConfigManage = 'config.manage';
    case DelegationManage = 'delegation.manage';

    // Sidebar pages (Kyle, 2026-11-24). Each is held by exactly the roles that
    // could open the page before, so no access changed; rows stay scoped by
    // VisibleToUserScope. The page checks it; the nav flag shows or hides.
    case CasesList = 'cases.list';        // Cases (/cases)
    case TrackingView = 'tracking.view';  // File Tracking (/tracking); the page left 2026-11-29, the permission stays seeded
    case AnalyticsView = 'analytics.view'; // Analytics (/analytics)

    /** Admin > Roles & Permissions: what the permission lets a holder do. Display only, never for checks. */
    public function label(): string
    {
        return match ($this) {
            self::CaseViewAll => 'See every submitted case',
            self::CaseViewAssigned => 'See the cases assigned to them',
            self::CaseSubmit => 'Submit requests (vendor)',
            self::CaseHistoryView => 'See a case\'s History',
            self::AssignmentReassign => 'Reassign a case to another officer',
            self::DocumentUpload => 'Upload documents',
            self::DocumentDownload => 'Download documents',
            self::HardcopyConfirm => 'Record the hardcopy as received',
            self::CaseIntake => 'Take a case into the CMO\'s Office',
            self::CaseRouteToReview => 'Send a case to the Technocrats, CAB and Legal',
            self::CaseWithdraw => 'Withdraw a case',
            self::CaseWithdrawOwn => 'Withdraw their own request (vendor)',
            self::CaseRetractOwn => 'Retract and re-submit their own request (vendor)',
            self::CaseSetPriority => 'Set an application\'s priority (Critical, Vital or Essential)',
            self::CaseRejectFinal => 'Reject a case finally',
            self::TechnicalConsider => 'Record the technical review',
            self::FundingConfirm => 'Record the funding confirmation',
            self::FilePrepare => 'Create the file number',
            self::LegalConfirm => 'Record the legal review',
            self::NonObjectionGrant => 'Grant or refuse non-objection',
            self::LetterIssue => 'Issue the letter',
            self::QueryRaiseToVendor => 'Raise a query to the vendor',
            self::QueryForward => 'Forward queries',
            self::AdminAccess => 'Open the IT Admin console',
            self::UsersView => 'See users',
            self::UsersCreate => 'Create staff accounts',
            self::UsersInviteVendor => 'Invite vendor users',
            self::UsersUpdateRole => 'Change a user\'s role and details',
            self::UsersDisable => 'Disable and enable accounts',
            self::UsersMfaReset => 'Reset a user\'s MFA (lost phone)',
            self::UsersGrantAdmin => 'Give or remove the ICT Super Admin role',
            self::MfaAuthenticator => 'Sign in with an authenticator app',
            self::UsersSwitch => 'Act as another user to see and do what they can',
            self::AuditView => 'Read the audit log',
            self::SystemHealthView => 'See IT health',
            self::JobsRetry => 'Retry failed background jobs',
            self::ConfigManage => 'Manage configuration',
            self::DelegationManage => 'Manage delegations',
            self::CasesList => 'Open the Cases page',
            self::TrackingView => 'Open File Tracking',
            self::AnalyticsView => 'Open Analytics',
        };
    }

    /** Admin > Roles & Permissions: the heading the permission is listed under. Display only. */
    public function group(): string
    {
        return match ($this) {
            self::AdminAccess, self::UsersView, self::UsersCreate, self::UsersInviteVendor, self::UsersUpdateRole,
            self::UsersDisable, self::UsersMfaReset, self::UsersGrantAdmin, self::UsersSwitch, self::MfaAuthenticator, self::SystemHealthView, self::JobsRetry,
            self::ConfigManage => 'Users and IT administration',
            self::AuditView, self::CasesList, self::TrackingView, self::AnalyticsView, self::CaseViewAll,
            self::CaseViewAssigned, self::CaseHistoryView => 'Access and pages',
            self::QueryRaiseToVendor, self::QueryForward => 'Queries',
            self::DocumentUpload, self::DocumentDownload => 'Documents',
            default => 'Case work',
        };
    }

    /** The headings in the order the Roles & Permissions page shows them. */
    public const GROUPS = ['Access and pages', 'Case work', 'Queries', 'Documents', 'Users and IT administration'];

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
