<?php

namespace App\Http\Resources\Requests;

use App\Enums\AuditAction;
use App\Enums\CaseStatus;
use App\Models\AuditLog;
use App\Models\ProcurementCase;
use App\Models\ProcurementTypeDocument;
use App\Models\User;

/**
 * Kyle, 2026-12-16: the vendor's History tab on their request page. A view on
 * the case's audit log, limited to what the vendor's own organisation did:
 * rows on this case whose actor belongs to the case's organisation. The
 * Ministry's actions never appear (the vendor's Progress timeline covers
 * those as milestones).
 *
 * Only the actions in LABELS are shown, each as a fixed label. Metadata is
 * read for system values only (the status pair of a transition, a document's
 * purpose); no typed text is ever in it (CLAUDE.md), and none is sent.
 * Consecutive draft saves by the same person show once, with a count.
 */
final class VendorHistory
{
    public const TIMEZONE = 'America/Port_of_Spain';

    /** Upper bound on rows read for one case. */
    public const MAX_ROWS = 1000;

    /** Action => label. A transition is labelled from its status pair (transitionLabel). */
    public const LABELS = [
        AuditAction::CaseCreated->value => 'Draft Created',
        AuditAction::CaseDraftSaved->value => 'Draft Saved',
        AuditAction::DraftTypeChanged->value => 'Request Type Changed',
        AuditAction::CaseTransitioned->value => null,
        AuditAction::DocumentUploadReceived->value => 'Document Uploaded',
        AuditAction::DocumentWithdrawn->value => 'Document Removed',
        AuditAction::DocumentDownloaded->value => 'Document Downloaded',
        AuditAction::QueryMessagePosted->value => 'Replied To A Query',
        AuditAction::CasePrinted->value => 'Application Form Printed',
        AuditAction::CaseLetterExported->value => 'Application PDF Downloaded',
    ];

    /** Actions shown with the document's kind after the label. */
    private const WITH_DOCUMENT = [
        AuditAction::DocumentUploadReceived->value,
        AuditAction::DocumentWithdrawn->value,
    ];

    /**
     * @return list<array{id: int, label: string, detail: ?string, actor: string, count: int, at: string, at_label: string}>
     */
    public static function for(ProcurementCase $case, User $viewer): array
    {
        // The vendor's own organisation only; anyone else gets nothing here.
        if (! $viewer->isVendor() || (int) $viewer->org_id !== (int) $case->org_id) {
            return [];
        }

        $rows = AuditLog::query()
            ->leftJoin('users', 'users.id', '=', 'audit_logs.actor_user_id')
            ->where('audit_logs.case_id', $case->getKey())
            ->where('audit_logs.actor_type', 'user')
            ->where('audit_logs.actor_org_id', $case->org_id)
            ->whereIn('audit_logs.action', array_keys(self::LABELS))
            // The newest rows when there are more than the cap, then oldest first to group the saves.
            ->orderByDesc('audit_logs.occurred_at')
            ->orderByDesc('audit_logs.id')
            ->limit(self::MAX_ROWS)
            ->get(['audit_logs.id', 'audit_logs.action', 'audit_logs.actor_user_id', 'audit_logs.occurred_at', 'audit_logs.metadata', 'users.name as actor_name'])
            ->reverse();

        $documentLabels = null;
        $entries = [];

        foreach ($rows as $row) {
            $metadata = is_string($row->metadata) ? (json_decode($row->metadata, true) ?: []) : [];

            $label = $row->action === AuditAction::CaseTransitioned->value
                ? self::transitionLabel($metadata)
                : self::LABELS[$row->action];
            if ($label === null) {
                continue;
            }

            $detail = null;
            if (in_array($row->action, self::WITH_DOCUMENT, true)) {
                $documentLabels ??= ProcurementTypeDocument::where('procurement_type_id', $case->procurement_type_id)
                    ->get(['purpose', 'label'])
                    ->mapWithKeys(fn (ProcurementTypeDocument $d) => [$d->purpose->value => $d->label]);
                $purpose = is_string($metadata['purpose'] ?? null) ? $metadata['purpose'] : null;
                $detail = $purpose === null ? null : ($documentLabels[$purpose] ?? null);
            }

            $at = $row->occurred_at->setTimezone(self::TIMEZONE);
            $actor = $row->actor_name ?? 'A colleague';

            // Consecutive saves by the same person: one row, the latest time, with a count.
            $last = array_key_last($entries);
            if ($row->action === AuditAction::CaseDraftSaved->value && $last !== null
                && $entries[$last]['action'] === $row->action && $entries[$last]['actor_id'] === $row->actor_user_id) {
                $entries[$last]['count']++;
                $entries[$last]['at'] = $row->occurred_at->utc()->toIso8601ZuluString();
                $entries[$last]['at_label'] = $at->format('j M Y, g:i a');

                continue;
            }

            $entries[] = [
                'id' => (int) $row->id,
                'action' => $row->action,
                'actor_id' => $row->actor_user_id,
                'label' => $label,
                'detail' => $detail,
                'actor' => $actor,
                'count' => 1,
                'at' => $row->occurred_at->utc()->toIso8601ZuluString(),
                'at_label' => $at->format('j M Y, g:i a'),
            ];
        }

        // Newest first; the internal keys stay on the server.
        return array_values(array_map(
            fn (array $e) => array_diff_key($e, ['action' => true, 'actor_id' => true]),
            array_reverse($entries),
        ));
    }

    /** The vendor's own status changes, by their status pair; null for anything else. */
    private static function transitionLabel(array $metadata): ?string
    {
        $from = CaseStatus::tryFrom((string) ($metadata['from'] ?? ''));
        $to = CaseStatus::tryFrom((string) ($metadata['to'] ?? ''));

        return match (true) {
            $to === CaseStatus::WITHDRAWN => 'Request Withdrawn',
            $to === CaseStatus::RETRACTED => 'Request Retracted',
            $from === CaseStatus::RETRACTED && $to === CaseStatus::SUBMITTED => 'Request Re-submitted',
            $from === CaseStatus::DRAFT && $to === CaseStatus::SUBMITTED => 'Request Submitted',
            default => null,
        };
    }
}
