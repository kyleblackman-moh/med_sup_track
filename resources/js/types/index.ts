import { LucideIcon } from 'lucide-react';

/**
 * Shared by HandleInertiaRequests. Use `can` (permission names) for show/hide only;
 * never check roles or user_type in React. The server authorises every request.
 */
export interface Auth {
    user: User;
    can: string[];
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** The server's nav.section under which this item is active (URL prefix). */
    section?: string;
    /** QUERIES-1: a count badge after the label (hidden at 0). */
    count?: number;
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    can: { requests: boolean; cases: boolean };
    /** Kyle, 2026-12-13: the ICT Super Admin is acting as this user, else null. by: who switched in; label: their name and the role acted as ("Kyle Blackman - CMO"); account: whose account it is. Display only. */
    switched: { by: string; label: string; account: string } | null;
    /** Sidebar sections (show/hide only). Separate from `can`, which a page prop can replace. */
    nav: {
        /** The page the user lands on after sign-in (the crest's link). */
        home?: string;
        /** False for vendors (their home is Requests) and the ICT Super Admin (Administration only). */
        dashboard?: boolean;
        cmo_office: boolean;
        users: boolean;
        analytics?: boolean;
        queries?: boolean;
        /** Kyle, 2026-12-11: Non Objection Granted Letter (the vendor's letters; the same check as its route). */
        letters?: boolean;
        /** Kyle, 2026-12-16: the vendor's History page (the same check as its route). */
        history?: boolean;
        /** 2026-11-24: the Cases and File Tracking items (same checks as their routes). */
        cases?: boolean;
        /** Kyle, 2026-12-11: Applications in Queue (the same check as its route). */
        queue?: boolean;
        /** IT-ADMIN: the IT health page (/admin). */
        it_health?: boolean;
        /** Kyle, 2026-12-14: the Act As page. */
        act_as?: boolean;
        audit?: boolean;
        /** IT-ADMIN: the audit log URL for this user (console or /audit), or null. */
        audit_url?: string | null;
        section: string | null;
    };
    flash: { success: string | null; error: string | null; info: string | null };
    /** V2-4: the Ministry crest's URL once the file is supplied, else null (the sidebar shows the pill tile). */
    brand: { logo: string | null; photo: string | null };
    /** Signed out only: whether the database, queue and upload scanner answer. */
    operational: boolean | null;
    /** NOTIF-2: the bell's badge, counted at render time on the server. */
    unreadNotificationsCount: number;
    /** QUERIES-1: queries waiting on this user (the sidebar Queries badge). */
    openQueriesCount?: number;
    /** Kyle, 2026-12-11: what still waits to be sent (the Applications in Queue badge). */
    queuedSendsCount?: number;
    [key: string]: unknown;
}

// Exactly what the server shares; nothing else is sent to the browser.
export interface User {
    id: number;
    name: string;
    email: string;
    user_type: string;
    /** V2-4: the sidebar user card's second line, decided by the server (organisation for vendors, role names for staff). */
    subtitle: string | null;
    avatar?: string;
    email_verified_at?: string | null;
}
