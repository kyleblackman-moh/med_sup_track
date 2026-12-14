import { type StatusTone } from '@/types/cases';
import { type OptionList } from '@/types/requests';

/** IT-ADMIN: one row of Admin > Users (UserView::row). Every label and tone is server-made. */
export interface AdminUserRow {
    id: number;
    name: string;
    email: string;
    type: string;
    organisation: string;
    role: string;
    status_label: string;
    status_tone: StatusTone;
    mfa_label: string;
    mfa_tone: StatusTone;
    last_sign_in: string;
}

/** The detail page (UserView::detail). */
export interface AdminUserDetail extends AdminUserRow {
    /** Kyle, 2026-12-13: every role the user holds (a staff user may hold several). */
    role_values: string[];
    /** The request letter's sign-off lines under the name. */
    job_title: string | null;
    division: string | null;
    is_active: boolean;
    is_pending: boolean;
    is_locked: boolean;
    locked_until: string | null;
    mfa_enrolled: boolean;
    created_on: string;
    disabled_on: string | null;
}

export interface AdminUserPage {
    data: AdminUserRow[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

/** The list's query string (UserController::index). An empty string is "all". */
export interface AdminUserFilters {
    q: string;
    type: string;
    org: string;
    role: string;
    status: string;
    mfa: string;
}

export const NO_USER_FILTERS: AdminUserFilters = { q: '', type: '', org: '', role: '', status: '', mfa: '' };

/** A role option; `vendor` = the role belongs to a vendor organisation (the server validates the pairing). */
export type RoleOption = { value: string; label: string; vendor: boolean; description: string };

/** Kyle, 2026-12-13: the Users list header pills (every account, not the filtered page). */
export interface AdminUserSummary {
    accounts: number;
    mfa_missing: number;
}

/** Kyle, 2026-12-13: the Users list's Manage drawer (UserController::managed). */
export interface ManagedUser {
    user: AdminUserDetail;
    role_options: RoleOption[];
    change_role: boolean;
    reason_max: number;
    /** Kyle, 2026-12-14: show the Delete Permanently link (non-live servers only). */
    can_erase: boolean;
}

export interface AdminUserOptions {
    types: OptionList;
    organisations: OptionList;
    roles: RoleOption[];
    statuses: OptionList;
    mfa: OptionList;
}

/** Page-level hints from the server (UserController::show); every endpoint authorises itself. */
export interface UserAbilities {
    change_role: boolean;
    update_details: boolean;
    disable: boolean;
    enable: boolean;
    resend_activation: boolean;
    mfa_reset: boolean;
    /** Kyle, 2026-12-13: Act As This User. */
    switch_to: boolean;
}
