<?php

namespace App\Enums;

use App\Enums\Permission as P;

/**
 * Single source of truth for role names and the role → permission matrix.
 *
 * Roles are only referenced when assigning them to users and when seeding.
 * Authorisation code must check permissions, never these role names.
 */
enum Role: string
{
    case VendorApplicant = 'vendor_applicant';
    case CmoRegistry = 'cmo_registry';
    case Cmo = 'cmo';
    case Technocrat = 'technocrat';
    case CabOfficer = 'cab_officer';
    case LegalOfficer = 'legal_officer';
    case PsOffice = 'ps_office';
    case SystemAdmin = 'system_admin';
    case Auditor = 'auditor';

    /** Display label (for example the holder of a case). Display only, never for checks. */
    public function label(): string
    {
        return match ($this) {
            self::VendorApplicant => 'Vendor',
            self::CmoRegistry => 'CMO Registry',
            self::Cmo => 'CMO',
            self::Technocrat => 'Technocrat',
            self::CabOfficer => 'Cost and Budgeting',
            self::LegalOfficer => 'Legal Unit',
            self::PsOffice => 'PS Office',
            self::SystemAdmin => 'ICT Super Admin', // Kyle, 2026-12-03
            self::Auditor => 'Auditor',
        };
    }

    /**
     * The permissions granted to this role.
     *
     * @return list<P>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::VendorApplicant => [
                P::CaseSubmit, P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload,
                P::CaseWithdrawOwn, P::CaseRetractOwn, // CaseRetractOwn: Kyle, 2026-12-04
            ],
            self::CmoRegistry => [
                P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload, P::HardcopyConfirm,
                P::CaseIntake,
                P::CaseHistoryView, // Kyle, 2026-12-03 (Group E): the CMO's Office keeps History
                P::CasesList, P::TrackingView, // 2026-11-24: sidebar pages
            ],
            self::Cmo => [
                P::CaseViewAll, P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload,
                P::HardcopyConfirm, P::CaseIntake, P::CaseRouteToReview, P::QueryForward,
                P::QueryRaiseToVendor, // Kyle, 2026-12-03 (D3): the CMO may query the vendor
                P::FilePrepare, P::LetterIssue, P::CaseHistoryView, P::UsersInviteVendor,
                P::AssignmentReassign, P::DelegationManage, P::CaseWithdraw, P::CaseRejectFinal,
                P::CaseSetPriority, // Kyle, 2026-12-08: only the CMO applies Critical, Vital or Essential
                // No users.mfa.reset: a lost phone goes to ICT (Kyle, 2026-12-03)
                // Kyle, 2026-12-07: no audit.view; the audit log is for ICT only.
                P::CasesList, P::TrackingView, P::AnalyticsView, // 2026-11-24: sidebar pages
            ],
            self::Technocrat => [
                P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload,
                P::TechnicalConsider, P::QueryRaiseToVendor,
                P::CasesList, // their assigned cases only. No tracking.view (Kyle, 2026-12-03, Group E)
            ],
            self::CabOfficer => [
                P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload, P::FundingConfirm,
                P::CasesList, // their assigned cases only. No tracking.view (Kyle, 2026-12-03, Group E)
            ],
            self::LegalOfficer => [
                P::CaseViewAssigned, P::DocumentUpload, P::DocumentDownload, P::LegalConfirm,
                // Kyle, 2026-12-07: no audit.view; the audit log is for ICT only.
                P::CasesList, // their assigned cases only. No tracking.view (Kyle, 2026-12-03, Group E)
            ],
            self::PsOffice => [
                P::CaseViewAll, P::DocumentUpload, P::DocumentDownload,
                P::NonObjectionGrant, P::CaseHistoryView,
                P::CasesList, P::TrackingView, P::AnalyticsView, // 2026-11-24: sidebar pages
            ],
            // Users, configuration and the IT health of the system. ICT Super
            // Admin (Kyle, 2026-12-03): the only role that resets MFA and that
            // may give this role to others in Admin > Users (users.grant_admin).
            // The first one comes from app:user-grant-admin.
            // Kyle, 2026-12-13: "do everything all the roles can do". Case work
            // is done by acting as a user who holds the role (users.switch), so
            // every case check stays as it is; from its own account the role
            // only reads: every case, the Cases page and Analytics.
            self::SystemAdmin => [
                P::AdminAccess, P::UsersView, P::UsersCreate, P::UsersInviteVendor, P::UsersUpdateRole,
                P::UsersDisable, P::UsersMfaReset, P::UsersGrantAdmin, P::UsersSwitch, P::MfaAuthenticator, P::AuditView, P::SystemHealthView,
                P::JobsRetry, P::ConfigManage,
                P::CaseViewAll, P::CasesList, P::AnalyticsView,
            ],
            // IT-ADMIN: no audit.view (Kyle, 2026-11-22). Read-only case access (spec 4.1) is not built.
            self::Auditor => [],
        };
    }

    /** Admin > Roles & Permissions: one line on who holds the role. Display only. */
    public function description(): string
    {
        return match ($this) {
            self::VendorApplicant => 'A supplier\'s user. Submits requests and answers queries for their own organisation only.',
            self::CmoRegistry => 'The CMO\'s Registry. Receives the hardcopy and keeps the file moving.',
            self::Cmo => 'The CMO\'s Office. Routes cases, creates the file number, issues the letter and invites vendor users.',
            self::Technocrat => 'Records the technical review on the cases sent to the Technocrats.',
            self::CabOfficer => 'Cost and Budgeting. Records the funding confirmation.',
            self::LegalOfficer => 'The Legal Unit. Records the legal review.',
            self::PsOffice => 'The Permanent Secretary\'s Office. Grants or refuses non-objection.',
            self::SystemAdmin => 'ICT. Creates users, grants roles, resets MFA and watches IT health. Sees every case and Analytics, and acts as any other user to do their work.',
            self::Auditor => 'Reserved. Holds no permissions yet.',
        };
    }

    /**
     * ADMIN-1: the kind of account this role is assigned to. A vendor role
     * belongs to a VENDOR organisation; every other role to the MOH. Used only
     * when assigning a role (Admin > Users, app:user-create), never for access.
     */
    public function userType(): UserType
    {
        return $this === self::VendorApplicant ? UserType::Vendor : UserType::Staff;
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        return array_map(fn (P $p) => $p->value, $this->permissions());
    }
}
