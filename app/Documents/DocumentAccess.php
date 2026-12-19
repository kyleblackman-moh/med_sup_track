<?php

namespace App\Documents;

use App\Documents\Exceptions\UploadNotAllowed;
use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Shared authorisation for adding, replacing and withdrawing documents. */
final class DocumentAccess
{
    /**
     * Vendor users only (this slice), on a case they can see, while it is vendor
     * editable (a DRAFT, or RETRACTED), with document.upload under CasePolicy::act.
     * Given a $document (a withdraw), one from the submitted application of a
     * RETRACTED case is refused too.
     *
     * @throws AuthorizationException
     * @throws UploadNotAllowed
     */
    public static function authoriseChange(ProcurementCase $case, User $user, ?Document $document = null): void
    {
        $gate = Gate::forUser($user);
        $gate->authorize('view', $case);

        if (! $user->isVendor()) {
            throw new AuthorizationException('Only vendor users can change request documents.');
        }

        // Current status from the database, not the possibly stale model.
        $status = DB::table('cases')->where('id', $case->getKey())->value('status');
        if (CaseStatus::tryFrom((string) $status)?->isVendorEditable() !== true) {
            throw new UploadNotAllowed;
        }

        $gate->authorize('act', [$case, Permission::DocumentUpload->value]);

        if ($document !== null && $status === CaseStatus::RETRACTED->value && self::fromSubmittedApplication($document)) {
            throw new UploadNotAllowed(self::SUBMITTED_DOCUMENT);
        }
    }

    public const SUBMITTED_DOCUMENT = 'This document was part of the submitted application and cannot be removed. You can upload a new version instead.';

    /**
     * Kyle, 2026-12-04: a document created before the case's latest move into
     * RETRACTED belongs to the submitted application; one created after is the
     * vendor's own edit.
     */
    public static function fromSubmittedApplication(Document $document): bool
    {
        $retractedAt = DB::table('case_transitions')
            ->where('case_id', $document->case_id)
            ->where('to_status', CaseStatus::RETRACTED->value)
            ->max('created_at');

        return $retractedAt !== null && $document->created_at !== null
            && $document->created_at->copy()->utc()->lt(CarbonImmutable::parse($retractedAt, 'UTC'));
    }

    /** The same check, as a boolean for props (can_replace, can_withdraw). */
    public static function canChange(ProcurementCase $case, User $user, ?Document $document = null): bool
    {
        try {
            self::authoriseChange($case, $user, $document);

            return true;
        } catch (AuthorizationException|UploadNotAllowed) {
            return false;
        }
    }
}
