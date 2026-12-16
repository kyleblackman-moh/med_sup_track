<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\ScanStatus;
use App\Models\CaseQuery;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Queries\QueryAccess;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kyle, 2026-12-16: a file attached to a query message. Whoever can see the
 * message can open its files, and nobody else (QueryAccess::canSeeMessage):
 * a vendor only once the message is delivered to them, a named officer on a
 * forward without being on the case. The general document routes refuse these
 * files (DocumentPolicy). Anything else is 404: another case's or query's
 * file, a hidden message, a withdrawn file, or one not scanned clean.
 *
 * The staff route binds {queryCase} (QueryAccess::caseForQueryWork); the
 * vendor's binds {procurementCase}, scoped to their organisation.
 */
class QueryAttachmentController extends Controller
{
    public function staff(Request $request, ProcurementCase $queryCase, string $query, string $document): StreamedResponse
    {
        return $this->serve($request, $queryCase, $query, $document);
    }

    public function vendor(Request $request, ProcurementCase $procurementCase, string $query, string $document): StreamedResponse
    {
        abort_unless($request->user()->isVendor(), 404);

        return $this->serve($request, $procurementCase, $query, $document);
    }

    private function serve(Request $request, ProcurementCase $case, string $queryId, string $documentId): StreamedResponse
    {
        $user = $request->user();

        $query = CaseQuery::withoutGlobalScopes()->where('case_id', $case->getKey())->find($queryId);
        $file = $query === null ? null : Document::withoutGlobalScopes()
            ->where('case_id', $case->getKey())
            ->whereNotNull('query_message_id')
            ->find($documentId);
        $message = $file === null ? null : QueryMessage::query()
            ->where('query_id', $query->getKey())
            ->find($file->query_message_id);

        abort_if(
            $message === null
            || ! QueryAccess::canSeeMessage($user, $case, $query, $message)
            || $file->isWithdrawn()
            || $file->scan_status !== ScanStatus::CLEAN,
            404,
        );

        // Fail closed: the download is recorded before the file is sent.
        Audit::record(
            AuditAction::DocumentDownloaded,
            ['type' => 'document', 'id' => $file->getKey()],
            $file->case_id,
            ['document_id' => $file->getKey(), 'purpose' => $file->purpose->value, 'version' => $file->version, 'inline' => false, 'query_message_id' => $message->getKey()],
            $user,
        );

        $response = Storage::disk('documents')->response($file->storage_key, null, [
            'Content-Type' => $file->mime, // detected from content at upload, never from the name
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $file->original_name,
                preg_replace('/[^\x20-\x7E]/', '_', $file->original_name) ?: 'document',
            ),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
