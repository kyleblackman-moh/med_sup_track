import { PageContent } from '@/components/page-header';
import { AdditionalNotesSection } from '@/components/requests/ad-hoc/additional-notes-section';
import { ApprovalSoughtSection } from '@/components/requests/ad-hoc/approval-sought-section';
import { AwardedSupplierSection } from '@/components/requests/ad-hoc/awarded-supplier-section';
import { ExistingArrangementSection } from '@/components/requests/ad-hoc/existing-arrangement-section';
import { errorLookups, type FormApi } from '@/components/requests/ad-hoc/form-api';
import { FormPanel } from '@/components/requests/ad-hoc/form-panel';
import {
    fieldId,
    initialState,
    mergeSaved,
    newRow,
    quotationsFromAwards,
    swapSuppliers,
    toPayload,
    type FormState,
} from '@/components/requests/ad-hoc/form-state';
import { ItemTenderSection } from '@/components/requests/ad-hoc/item-tender-section';
import { PreviousPurchaseSection } from '@/components/requests/ad-hoc/previous-purchase-section';
import { QuotationSection } from '@/components/requests/ad-hoc/quotation-section';
import { RequestTypeSection } from '@/components/requests/ad-hoc/request-type-section';
import { IssuesPanel, SubmitDialog, summaryItems } from '@/components/requests/ad-hoc/review';
import { SaveChip } from '@/components/requests/ad-hoc/save-chip';
import { StockSection } from '@/components/requests/ad-hoc/stock-section';
import { useAutosave } from '@/components/requests/ad-hoc/use-autosave';
import { VariationAssessmentSection } from '@/components/requests/ad-hoc/variation-assessment-section';
import { VariationRecommendationSection } from '@/components/requests/ad-hoc/variation-recommendation-section';
import { VariationRequestedSection } from '@/components/requests/ad-hoc/variation-requested-section';
import { VariationSection } from '@/components/requests/ad-hoc/variation-section';
import { CaseHero } from '@/components/requests/case-hero';
import { DeleteDraftDialog } from '@/components/requests/delete-draft-dialog';
import { FlashMessages } from '@/components/requests/flash-messages';
import { RetractedNotice } from '@/components/requests/retracted-notice';
import { SupportingDocuments } from '@/components/requests/supporting-documents';
import { ProgressStrip, type ProgressCount, type ProgressItem } from '@/components/ui/progress-strip';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import { useCanonicalUrl } from '@/hooks/use-canonical-url';
import AppLayout, { withAppShell } from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import {
    type AdHocPageProps,
    type ChildSection,
    type FormSectionKey,
    type FormSectionView,
    type RequestFormView,
    type SavedFlash,
} from '@/types/ad-hoc';
import { Head, router } from '@inertiajs/react';
import { CircleAlert, Eye, FileDown, Info, LoaderCircle, Save, Send, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState, type ButtonHTMLAttributes, type ReactNode } from 'react';

/** Kyle, 2026-12-15: a ready draft opens the submit confirmation here; only the blocked state shows issues. */
type Review = 'none' | 'issues';

/** The props a save, a type change or a review reloads (never the whole page). */
const FORM_PROPS = ['case', 'request_sections', 'form', 'documents', 'previous_upload'];

/** What an upload reloads while its file is checked. */
const UPLOAD_PROPS = ['documents', 'previous_upload', 'request_sections', 'form'];

/** The action bar's two button styles (daisyUI btn): the one primary action, and the outline secondary actions. */
const BAR_BUTTON = {
    default: 'btn-primary',
    outline: 'btn-outline',
} as const;

/** A daisyUI button of the action bar: 44px below md, the daisyUI field height from md, label capitalised. */
function BarButton({ variant, className, ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant: keyof typeof BAR_BUTTON }) {
    return <button type="button" className={cn('btn capitalize max-md:h-11', BAR_BUTTON[variant], className)} {...props} />;
}

/** Focus a field by id, or the first control inside a table, list or fieldset with that id. */
function focusTarget(id: string) {
    const target = document.getElementById(id);
    if (!target) {
        return;
    }
    // A field inside a collapsed block (a quotation's supplier block): open it first so the field can take focus.
    for (let closed = target.closest('details:not([open])'); closed; closed = closed.parentElement?.closest('details:not([open])') ?? null) {
        (closed as HTMLDetailsElement).open = true;
    }
    const control = target.matches('input, select, textarea, button, [tabindex]')
        ? target
        : target.querySelector<HTMLElement>('input:not([disabled]), select:not([disabled]), textarea, button');
    target.scrollIntoView({ block: 'center' });
    (control ?? target).focus({ preventScroll: true });
}

/**
 * The request form (slice V2-2): one scrolling page. The sections the server
 * marks visible (V2-5: section 1 holds the type cards), numbered and in the server's order, with
 * a sticky progress strip and a sticky action bar. Local state is the source
 * of truth while editing and is autosaved; the server validates every save,
 * computes and formats every figure, and decides what is complete and what
 * is optional (the "form" prop). Issues show only after Review and submit.
 */
/** Kyle, 2026-12-09: the step bar's one- or two-word names, so every step fits on one row. */
const STEP_NAME: Record<FormSectionKey, string> = {
    request_type: 'Type',
    item_tender: 'Item',
    variation_details: 'MoH Approval',
    awarded_supplier: 'Supplier',
    existing_arrangement: 'Orders',
    previous_purchase: 'Previous',
    stock: 'Stock',
    quotation_comparison: 'Quotations',
    variation_requested: 'Variation',
    variation_assessment: 'Assessment',
    variation_recommendation: 'Recommendation',
    approval_sought: 'Approval',
    additional_notes: 'Notes',
    documents: 'Docs',
};

export default function AdHocEdit({
    case: detail,
    request_sections,
    form,
    config,
    documents,
    previous_purchases,
    previous_upload,
    errors,
    hardcopy_notice,
    draft_number,
    can,
}: AdHocPageProps) {
    const [state, setState] = useState<FormState>(() => initialState(detail));
    const stateRef = useRef(state);
    stateRef.current = state;

    const [showIssues, setShowIssues] = useState(false);
    const [review, setReview] = useState<Review>('none');
    const [reviewFailed, setReviewFailed] = useState(false);
    const [deleting, setDeleting] = useState(false);
    // Kyle, 2026-12-09: the type just chosen, shown at once while it saves in the background (null: none pending).
    const [pendingType, setPendingType] = useState<string | null>(null);
    const typeRequest = useRef<string | null>(null);
    const typeQueue = useRef<Promise<void>>(Promise.resolve());
    // V2-4: Save draft is pending while it waits for the autosave to finish.
    const [savingDraft, setSavingDraft] = useState(false);
    // MASTER.md section 7: Review and Submit is busy while it saves and asks the server (no second press).
    const [reviewing, setReviewing] = useState(false);
    // Kyle, 2026-12-15: Send to MOH asks for confirmation here; the request is sent from this page.
    const [confirming, setConfirming] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [typeHidSections, setTypeHidSections] = useState(false);
    // FORM-SAVE-1 (A3): the server's notice when the type was saved but other edits are pending.
    const [typeNotice, setTypeNotice] = useState<string | null>(null);
    // V2-5: the note after the previous-request answer changes from Yes to No.
    const [variationHidden, setVariationHidden] = useState(false);
    const panelRef = useRef<HTMLElement | null>(null);

    const autosave = useAutosave({
        url: route('requests.update', detail.id),
        payload: () => toPayload(stateRef.current),
        onSaved: (page) => {
            const saved = (page.props as { saved?: SavedFlash | null }).saved;
            if (saved) {
                setState((current) => mergeSaved(current, saved));
            }
        },
    });

    // FORM-SAVE-1 (A4): in-app navigation (sidebar, breadcrumbs, links) asks before leaving
    // edits that are not saved yet, or that the last save left out. In memory only; the
    // browser's own unload warning stays (useAutosave). Hover prefetches, partial reloads,
    // non-GET visits (the autosave, submit, delete) and this page itself pass.
    const unsavedRef = useRef(autosave.hasUnsaved);
    unsavedRef.current = autosave.hasUnsaved;
    useEffect(
        () =>
            router.on('before', (event) => {
                const visit = event.detail.visit;
                if (visit.method !== 'get' || visit.prefetch || visit.only.length > 0 || visit.url.pathname === window.location.pathname) {
                    return;
                }
                if (unsavedRef.current() && !window.confirm(config.messages.leave_unsaved)) {
                    event.preventDefault();
                }
            }),
        [config.messages.leave_unsaved],
    );

    const visibleKeys = (view: RequestFormView) => view.sections.filter((section) => section.visible).map((section) => section.key);

    /**
     * The server's section list for a type, variation kind and previous-request answer (undefined on an older page).
     * Kyle, 2026-12-16: the kind counts as chosen, not as last saved: a ticked reason with a variation has no awards.
     */
    const layoutFor = (code: string, kind: string, previous: boolean | null) =>
        form.layouts?.[form.layout_codes?.[code]?.[kind] ?? code]?.[previous === true ? 'yes' : 'other'];
    const shownKind = String(state.requisition.variation_kind ?? '');

    /**
     * Kyle, 2026-12-09: the sections shown now: the server's list for the chosen type and answer
     * (so a change shows at once), with each section's state from the last save; a section the
     * last save did not show starts as Not Complete, or Optional when nothing in it is required.
     */
    const shownType = pendingType ?? detail.request_type ?? '';
    const layout = layoutFor(shownType, shownKind, state.previousRequest);
    const savedByKey = new Map(form.sections.map((section) => [section.key, section]));
    // The rules the last save used, to tell whether a section's state still holds.
    const savedRules = new Map(
        (
            layoutFor(detail.request_type ?? '', String(detail.requisition?.variation_kind ?? ''), detail.previous_request_in_cycle)?.sections ?? []
        ).map((section) => [section.key, section]),
    );
    const sections: FormSectionView[] = layout
        ? [
              ...layout.sections.map((section, index): FormSectionView => {
                  const saved = savedByKey.get(section.key);
                  const fresh = section.note ? 'blocked' : section.optional ? 'optional' : 'incomplete';
                  const rule = savedRules.get(section.key);
                  const sameRule = saved?.visible && rule?.optional === section.optional && rule.note === section.note;

                  return {
                      key: section.key,
                      label: section.label,
                      number: index + 1,
                      visible: true,
                      state: sameRule ? saved.state : fresh,
                      note: section.note,
                      required: section.required,
                  };
              }),
              ...form.sections
                  .filter((section) => !layout.sections.some((shown) => shown.key === section.key))
                  .map((section) => ({ ...section, number: null, visible: false })),
          ]
        : form.sections;
    const shownKeys = sections.filter((section) => section.visible).map((section) => section.key);

    /**
     * Kyle, 2026-12-09: the chosen type shows at once: the card is selected and
     * the form switches to that type's sections (the server's own list, from
     * form.layouts). Then, in the background, what was typed is saved and the
     * type is changed through the server, reloading only the form's props
     * without rebuilding the page (preserveState). If the change fails the
     * form goes back to the saved type and shows the error.
     *
     * FORM-SAVE-1 (A3): the type is its own request and never waits on the
     * other edits being valid: a partial save carries on, and if the save
     * failed (network or server) the type is still sent, with a notice that
     * the other edits are not saved yet.
     */
    const changeType = (code: string, kind: string) => {
        const before = shownKeys;
        const after = layoutFor(code, kind, state.previousRequest)?.sections.map((section) => section.key);
        typeRequest.current = code;
        setPendingType(code);
        setTypeNotice(null);
        setReview('none');
        if (after) {
            setTypeHidSections(before.some((key) => !after.includes(key)));
        }
        // Kyle, 2026-12-09: one type save at a time, in the order chosen, so a quick second choice is the
        // one that sticks; a choice overtaken before its turn is never sent.
        typeQueue.current = typeQueue.current.then(async () => {
            if (typeRequest.current !== code) {
                return;
            }
            // Kyle, 2026-12-16: a variation kind chosen with the type is in the payload after the next render.
            await new Promise((resolve) => window.setTimeout(resolve, 0));
            const othersSaved = await autosave.flush({ immediate: true });
            if (typeRequest.current !== code) {
                return; // another type was chosen while this one waited for the save
            }
            await new Promise<void>((resolve) =>
                router.put(
                    route('requests.type', detail.id),
                    { procurement_type: code },
                    {
                        preserveState: true,
                        preserveScroll: true,
                        // In the background: no page loading bar, and the autosave is not cancelled.
                        async: true,
                        showProgress: false,
                        only: FORM_PROPS,
                        onSuccess: (page) => {
                            const saved = visibleKeys((page.props as unknown as { form: RequestFormView }).form);
                            setTypeHidSections(before.some((key) => !saved.includes(key)));
                            if (!othersSaved) {
                                setTypeNotice(config.messages.type_saved_others_pending);
                            }
                        },
                        onFinish: () => {
                            if (typeRequest.current === code) {
                                typeRequest.current = null;
                                setPendingType(null);
                            }
                            resolve();
                        },
                    },
                ),
            );
        });
    };

    /**
     * Kyle, 2026-12-16: a choice on the type cards: the type, and the variation kind that goes with it. A kind
     * chosen on the type already shown only needs a save. The note shows if a section was hidden.
     */
    const chooseType = (code: string, kind: string = shownKind) => {
        const kindChanged = kind !== shownKind;
        if (kindChanged) {
            update((current) => ({ ...current, requisition: { ...current.requisition, variation_kind: kind } }));
        }
        if (code !== shownType) {
            changeType(code, kind);

            return;
        }
        if (kindChanged) {
            const after = layoutFor(code, kind, state.previousRequest)?.sections.map((section) => section.key);
            setTypeHidSections(after !== undefined && shownKeys.some((key) => !after.includes(key)));
            // The kind is in the payload after the next render.
            window.setTimeout(() => void autosave.flush({ immediate: true }), 0);
        }
    };

    // Kyle, 2026-12-14: on a Tender Excess the quotations follow the awards (the server's list of types).
    const fromAwards = config.quotations_from_awards.types.includes(shownType);

    const update = (change: (current: FormState) => FormState) => {
        setState((current) => {
            const next = change(current);

            return fromAwards ? quotationsFromAwards(next, config.quotations_from_awards.locked) : next;
        });
        autosave.changed();
    };

    const updateRows = (section: ChildSection, change: (rows: FormState['rows'][ChildSection]) => FormState['rows'][ChildSection]) =>
        update((current) => ({ ...current, rows: { ...current.rows, [section]: change(current.rows[section]) } }));

    const removeRow = (section: ChildSection, rowKey: string) =>
        update((current) => {
            const removed = current.rows[section].find((row) => row.key === rowKey);
            const rows = { ...current.rows, [section]: current.rows[section].filter((row) => row.key !== rowKey) };
            // An order loses its supplier when the award row goes (the server does the same).
            if (section === 'tender_awards' && removed?.id != null) {
                rows.purchase_orders = rows.purchase_orders.map((row) =>
                    row.values.award_id === String(removed.id) ? { ...row, values: { ...row.values, award_id: '' } } : row,
                );
            }

            return { ...current, rows };
        });

    const addRow = (section: ChildSection) => {
        const row = newRow(section);
        updateRows(section, (rows) => [...rows, row]);
        // Focus the new row's first control once it is on the page.
        window.setTimeout(() => document.querySelector<HTMLElement>(`[id^="${fieldId.cell(section, row.key, '')}"]`)?.focus(), 0);
    };

    const sectionByKey = new Map(sections.map((section) => [section.key, section]));
    const notSavedItems = autosave.partial?.items ?? [];
    const notSavedErrors = Object.fromEntries(notSavedItems.map((item) => [item.key, item.message]));

    const api: FormApi = {
        state,
        detail,
        config,
        form,
        setField: (name, value) => update((current) => ({ ...current, requisition: { ...current.requisition, [name]: value } })),
        setPreviousRequest: (value) => {
            if (state.previousRequest === true && value === false) {
                setVariationHidden(true);
            }
            update((current) => ({ ...current, previousRequest: value }));
            // Save now, so the server shows or hides Subsequently Approved by MoH straight away.
            // Immediate: without it the save waited out the 5-second gap after the last autosave.
            window.setTimeout(() => void autosave.flush({ immediate: true }), 0);
        },
        setVariationKind: (value) => {
            update((current) => ({ ...current, requisition: { ...current.requisition, variation_kind: value } }));
            // Kyle, 2026-11-30: save now, so the server lays the form out for the kind straight away.
            window.setTimeout(() => void autosave.flush({ immediate: true }), 0);
        },
        setCell: (section, rowKey, name, value) =>
            updateRows(section, (rows) => rows.map((row) => (row.key === rowKey ? { ...row, values: { ...row.values, [name]: value } } : row))),
        addRow,
        removeRow,
        quotationsFromAwards: fromAwards,
        swapQuotationSuppliers: (rowKey, otherKey) =>
            update((current) => swapSuppliers(current, config.quotations_from_awards.locked, rowKey, otherKey)),
        awardsShown: shownKeys.includes('awarded_supplier'),
        optional: (section, field) => {
            const required = sectionByKey.get(section)?.required[field];

            return required === undefined ? undefined : !required;
        },
        // FORM-SAVE-1 (A2): what the last draft save left out shows inline like any save error.
        ...errorLookups({ saveErrors: { ...(errors ?? {}), ...notSavedErrors }, sections: request_sections, showIssues }),
    };

    /**
     * V2-4: Save draft saves now through the same autosave (the same update
     * route and validation). A failure shows in the save chip with its retry.
     */
    const saveDraft = async () => {
        setSavingDraft(true);
        try {
            await autosave.flush();
        } finally {
            setSavingDraft(false);
        }
    };

    /**
     * Save everything, then ask the server what (if anything) still needs
     * doing. Kyle, 2026-12-15: a ready draft opens the submit confirmation on
     * this page (no other page); a blocked one stays with the error summary.
     */
    const startSend = async () => {
        setReviewing(true);
        const saved = await autosave.flush();
        if (!saved) {
            setReviewFailed(true);
            setReviewing(false);

            return;
        }
        setReviewFailed(false);
        // FORM-SAVE-1: Review and Submit stays strict. Fields the last save left out block it like any issue.
        const fieldsLeftOut = autosave.hasUnsaved();
        router.reload({
            only: FORM_PROPS,
            onSuccess: (page) => {
                const latest = (page.props as unknown as AdHocPageProps).request_sections;
                const blocked = fieldsLeftOut || latest.some((section) => section.issues.length > 0);
                if (!blocked) {
                    setConfirming(true);

                    return;
                }
                setShowIssues(true);
                setReview('issues');
                window.setTimeout(() => {
                    panelRef.current?.scrollIntoView({ block: 'start' });
                    panelRef.current?.focus();
                }, 0);
            },
            onFinish: () => setReviewing(false),
        });
    };

    /** Submit through the existing route. Refused (something changed meanwhile): the form reloads with what is missing. */
    const submit = () =>
        router.post(
            route('requests.submit', detail.id),
            {},
            {
                onStart: () => setSubmitting(true),
                onError: () => {
                    setConfirming(false);
                    router.reload({ only: FORM_PROPS });
                },
                onFinish: () => setSubmitting(false),
            },
        );

    // Kyle, 2026-12-09: the address bar reads the drug name ("/requests/panadol-500mg-<id>").
    useCanonicalUrl(route('requests.edit', detail.url_key, false));

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Requests', href: route('requests.index') },
        // V2-4 (design.md section 6): the last crumb is the reference, or "New Request" before there is one.
        { title: detail.reference_no ?? 'New Request', href: route('requests.edit', detail.url_key) },
    ];

    const issuesOf = (key: FormSectionKey) => (showIssues ? (request_sections.find((section) => section.key === key)?.issues ?? []) : []);

    // V2-2b: every section is the stacked panel (design.md section 7).
    const body: Record<FormSectionKey, ReactNode> = {
        // V2-5: section 1, the type cards with the tender cycle and the previous-request question.
        request_type: (
            <RequestTypeSection
                api={api}
                typeChoice={
                    detail.type_options && {
                        value: shownType,
                        options: detail.type_options,
                        onChange: chooseType,
                        disabled: false,
                        error: errors?.procurement_type,
                        showHiddenNote: typeHidSections,
                    }
                }
                showVariationHiddenNote={variationHidden}
            />
        ),
        item_tender: <ItemTenderSection api={api} />,
        variation_details: <VariationSection api={api} />,
        awarded_supplier: <AwardedSupplierSection api={api} />,
        existing_arrangement: <ExistingArrangementSection api={api} />,
        previous_purchase: (
            <PreviousPurchaseSection api={api} applications={previous_purchases ?? []} upload={previous_upload ?? null} reloadProps={UPLOAD_PROPS} />
        ),
        stock: <StockSection api={api} />,
        quotation_comparison: <QuotationSection api={api} />,
        additional_notes: <AdditionalNotesSection api={api} />,
        // Kyle, 2026-11-30: Change of Manufacturer/Country of Origin; the server shows them from Task 8 on.
        variation_requested: <VariationRequestedSection api={api} />,
        variation_assessment: <VariationAssessmentSection api={api} />,
        variation_recommendation: <VariationRecommendationSection api={api} />,
        approval_sought: <ApprovalSoughtSection api={api} />,
        documents: (
            <div
                id={fieldId.table('documents')}
                tabIndex={-1}
                className="rounded-box focus-visible:outline-primary outline-offset-2 focus-visible:outline-2"
            >
                <SupportingDocuments
                    caseId={detail.id}
                    // Kyle, 2026-12-16: the previous application shows in its own section, when the form has one.
                    groups={documents.filter((group) => group.purpose !== 'previous_application' || !shownKeys.includes('previous_purchase'))}
                    rules={config.uploads}
                    reloadProps={UPLOAD_PROPS}
                    embedded
                />
            </div>
        ),
    };

    const visible = sections.filter((section) => section.visible);

    // v0.4 readiness: what still blocks Review and Submit, from the last save (the server's issues, or
    // the fields that save left out). The bar counts them and links to the first.
    const readiness = summaryItems(request_sections, notSavedItems, state);
    const toFix = readiness.length;

    /** "{n} items to fix": show every issue inline and in the summary, then go to the first one. */
    const showFirstProblem = () => {
        setShowIssues(true);
        setReview('issues');
        const first = readiness[0];
        if (first?.target) {
            window.setTimeout(() => focusTarget(first.target), 0);
        }
    };

    // V2-4b: the strip shows position (the server's visible sections, in order). Kyle, 2026-12-09: short step
    // names, a check on each complete section and one counter of the required sections that are complete.
    const progress: ProgressItem[] = visible.map((section) => ({
        key: section.key,
        label: section.label,
        // Kyle, 2026-12-17: on a Tender Excess this step has the section's full name, Excess Quantity Required.
        short: fromAwards && section.key === 'quotation_comparison' ? undefined : STEP_NAME[section.key],
        number: section.number ?? undefined,
        href: `#section-${section.key}`,
        done: section.state === 'complete',
    }));
    // The required sections: not optional for this type (the server's layout), else not shown as Optional.
    const optionalKeys = new Set((layout?.sections ?? []).filter((section) => section.optional).map((section) => section.key));
    const required = visible.filter((section) => (layout ? !optionalKeys.has(section.key) : section.state !== 'optional'));
    const progressCount: ProgressCount = {
        done: required.filter((section) => section.state === 'complete').length,
        total: required.length,
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Request" />

            {/* V2-2c: PageContent owns the canvas padding and the 20px between the header, the strip and the first section. */}
            <PageContent>
                {/* V2-4 Stage B: the case hero (design.md section 7), from the server's hero prop. V2-4b: it
                    holds the page's one h1; there is no separate page heading. The form's actions and the
                    autosave state are in the sticky action bar (CLAUDE.md, UI). */}
                <CaseHero hero={detail.hero} eyebrow="Application Submission" />

                <FlashMessages />
                {detail.retracted && <RetractedNotice />}
                {reviewFailed && (
                    <div role="alert" className="alert alert-error alert-soft text-sm">
                        <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
                        <span>Your latest changes could not be saved, so the request was not reviewed. Try again.</span>
                    </div>
                )}
                {/* FORM-SAVE-1 (A5d): the one error summary, at the top, when Review and Submit is blocked. */}
                {review === 'issues' && (
                    <IssuesPanel
                        panelRef={panelRef}
                        heading={notSavedItems.length > 0 ? (autosave.partial?.heading ?? null) : form.issue_heading}
                        items={summaryItems(request_sections, notSavedItems, state)}
                        onJump={focusTarget}
                    />
                )}
                {typeNotice && (
                    <div role="status" className="alert alert-info alert-soft text-sm">
                        <Info aria-hidden="true" className="size-4 shrink-0" />
                        <span>{typeNotice}</span>
                    </div>
                )}

                <div data-sticky-strip className="bg-base-200/95 sticky top-16 z-10 -mx-4 px-4 py-3 md:-mx-6 md:px-6 lg:top-0 print:hidden">
                    <ProgressStrip items={progress} count={progressCount} label="Form sections" />
                </div>

                {/* 24px between sections (design.md section 5). */}
                <div className="space-y-6">
                    {visible.map((section) => (
                        <FormPanel key={section.key} section={section} issues={issuesOf(section.key)}>
                            {body[section.key]}
                        </FormPanel>
                    ))}
                </div>

                {/* V2-4: the white card action bar at the end of the content (design.md section 7). */}
                <StickyActionBar
                    left={
                        can.delete && (
                            <BarButton variant="outline" className="btn-error" onClick={() => setDeleting(true)}>
                                <Trash2 aria-hidden="true" className="size-4" />
                                Delete Draft
                            </BarButton>
                        )
                    }
                    right={
                        <>
                            <SaveChip
                                status={autosave.status}
                                savedAt={autosave.savedAt}
                                partialText={autosave.partial?.status}
                                onRetry={autosave.retry}
                            />
                            {/* Kyle, 2026-12-15: View opens what was last saved (the read-only Review page) in a new tab. */}
                            <div className="tooltip" data-tip="View Your Request">
                                <a
                                    href={route('requests.review', detail.url_key)}
                                    target="_blank"
                                    rel="noopener"
                                    className="btn btn-outline btn-square max-md:size-11"
                                    aria-label="View Your Request (opens in a new tab)"
                                >
                                    <Eye aria-hidden="true" className="size-4" />
                                </a>
                            </div>
                            {/* Export, the application form (a PDF for now, Kyle 2026-12-15), once nothing is left to fix (the server checks too). */}
                            {can.submit && toFix === 0 ? (
                                <a href={route('requests.export', detail.id)} className="btn btn-outline capitalize max-md:h-11" download>
                                    <FileDown aria-hidden="true" className="size-4" />
                                    Export
                                </a>
                            ) : (
                                <button
                                    type="button"
                                    className="btn btn-outline capitalize max-md:h-11"
                                    disabled
                                    aria-describedby="review-submit-blocked"
                                >
                                    <FileDown aria-hidden="true" className="size-4" />
                                    Export
                                </button>
                            )}
                            {can.edit && (
                                <BarButton variant="outline" disabled={savingDraft} onClick={() => void saveDraft()}>
                                    <Save aria-hidden="true" className="size-4" />
                                    {savingDraft ? 'Saving…' : detail.retracted ? 'Save Changes' : 'Save'}
                                </BarButton>
                            )}
                            {/* v0.4: while anything blocks, the count links to the first problem and Review and Submit waits. */}
                            {toFix > 0 && (
                                <button
                                    type="button"
                                    className="btn btn-ghost text-error capitalize max-md:h-11"
                                    aria-describedby="review-submit-blocked"
                                    onClick={showFirstProblem}
                                >
                                    <CircleAlert aria-hidden="true" className="size-4" />
                                    {toFix} {toFix === 1 ? 'item' : 'items'} to fix
                                </button>
                            )}
                            {/* One primary action per view. Kyle, 2026-12-15: Send to MOH saves, then asks for confirmation here. */}
                            <BarButton
                                variant="default"
                                disabled={reviewing || submitting || toFix > 0 || !can.submit}
                                aria-busy={reviewing || submitting || undefined}
                                aria-describedby={toFix > 0 ? 'review-submit-blocked' : undefined}
                                onClick={() => void startSend()}
                            >
                                {reviewing ? (
                                    <LoaderCircle aria-hidden="true" className="size-4 motion-safe:animate-spin" />
                                ) : (
                                    <Send aria-hidden="true" className="size-4" />
                                )}
                                Send to MOH
                            </BarButton>
                        </>
                    }
                />
                <span id="review-submit-blocked" className="sr-only">
                    Send to MOH and Export are available once nothing is left to fix.
                </span>
            </PageContent>

            <SubmitDialog
                open={confirming}
                onOpenChange={setConfirming}
                hardcopyNotice={hardcopy_notice}
                resubmit={detail.retracted}
                reference={detail.reference_no}
                draftNumber={draft_number}
                submitting={submitting}
                onConfirm={submit}
            />

            <DeleteDraftDialog
                caseId={deleting ? detail.id : null}
                onClose={() => setDeleting(false)}
                // Nothing more is saved; a save already sent finishes first, so it cannot land after the delete.
                onBeforeDelete={() => {
                    autosave.stop();

                    return autosave.flush();
                }}
            />
        </AppLayout>
    );
}

AdHocEdit.layout = withAppShell;
