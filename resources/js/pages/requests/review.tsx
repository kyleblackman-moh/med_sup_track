import { PageContent } from '@/components/page-header';
import { IssuesPanel, type SummaryItem } from '@/components/requests/ad-hoc/review';
import { CaseHero } from '@/components/requests/case-hero';
import { FlashMessages } from '@/components/requests/flash-messages';
import { RequestSummary } from '@/components/requests/request-summary';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { useCanonicalUrl } from '@/hooks/use-canonical-url';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type AdHocDetail } from '@/types/ad-hoc';
import { type RequestSummaryView } from '@/types/summary';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

/** OVERNIGHT-3 (A1): one line of what still blocks a submit, built by the server (RequestReview::blockers). */
interface Blocker {
    key: string;
    section_label: string;
    message: string;
    /** The form, at the line's section (/requests/{case}/edit#section-key). */
    href: string;
}

interface Props {
    case: AdHocDetail;
    summary: RequestSummaryView | null;
    blockers: Blocker[];
    issue_heading: string | null;
    description: string;
    not_ready_reason: string | null;
    hardcopy_notice: string;
    can: { submit: boolean; requests: boolean };
}

/**
 * OVERNIGHT-3 (A1): Review as its own page (the vendor's own DRAFT only; the
 * server answers 404 or redirects otherwise). The case hero holds the page's
 * one h1. Kyle, 2026-12-15: view only. The form's View button opens it in a new
 * tab to show what was last saved; Send to MOH and Export live on the form. It
 * shows the read-only RequestSummary, the server's list of what is missing
 * (linking back to the form) and Back to Edit.
 */
export default function Review({ case: detail, summary, blockers, issue_heading, description }: Props) {
    const items: SummaryItem[] = blockers.map((blocker) => ({
        key: blocker.key,
        sectionLabel: blocker.section_label,
        message: blocker.message,
        target: '',
        href: blocker.href,
    }));

    // Kyle, 2026-12-09: the address bar reads the drug name ("/requests/panadol-500mg-<id>").
    useCanonicalUrl(route('requests.review', detail.url_key, false));

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Requests', href: route('requests.index') },
        { title: detail.reference_no ?? 'New Request', href: route('requests.edit', detail.url_key) },
        { title: 'Review', href: route('requests.review', detail.url_key) },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Review Your Request" />

            {/* Full width beside the drawer: px-4 py-4, lg:px-6 (PageContent's md:p-6 reset to p-4 first). */}
            <PageContent className="space-y-4 px-4 py-4 md:p-4 lg:px-6">
                <CaseHero hero={detail.hero} />

                <FlashMessages />

                <section aria-labelledby="review-heading" className="space-y-1">
                    <h2 id="review-heading" className="text-xl font-bold capitalize">
                        Review Your Request
                    </h2>
                    <p className="text-base-content/70 text-sm">{description}</p>
                </section>

                <IssuesPanel heading={issue_heading} items={items} announce={false} />

                {summary && <RequestSummary summary={summary} idPrefix="review" />}

                <StickyActionBar
                    left={
                        <Link href={route('requests.edit', detail.url_key)} className="btn btn-outline capitalize max-md:h-11">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            Back to Edit
                        </Link>
                    }
                />
            </PageContent>
        </AppLayout>
    );
}

Review.layout = withAppShell;
