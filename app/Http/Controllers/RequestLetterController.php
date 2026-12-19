<?php

namespace App\Http\Controllers;

use App\Letters\RequestLetter;
use App\Models\ProcurementCase;
use App\Submissions\SubmissionReadiness;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The request letter PDF (Kyle, 2026-11-24). It is the request's print and
 * export output (it replaces a separate browser print page).
 *
 * Vendor: own organisation, any status (a DRAFT carries the watermark). Staff:
 * anyone who can view the case. Another organisation's case, and a DRAFT for
 * staff, is 404 through the global scope on route model binding. A type with no
 * letter (the old Pharm / Non-Pharm forms, no type chosen yet) is 404.
 */
class RequestLetterController extends Controller
{
    public function vendor(Request $request, ProcurementCase $procurementCase): StreamedResponse
    {
        return $this->export($request, $procurementCase, RequestLetter::VENDOR);
    }

    /**
     * Kyle, 2026-12-15: Export gives a PDF until the Word library (phpoffice/phpword) is
     * installed on the server; set this to true to switch back to the Word document.
     */
    public const EXPORT_AS_WORD = false;

    /**
     * Kyle, 2026-12-14: the vendor's Export, the application form only (signed, then
     * uploaded as a PDF). Before submission it is available once all the criteria are
     * met (SubmissionReadiness); 403 until then. Own organisation only (404).
     */
    public function exportForm(Request $request, ProcurementCase $procurementCase, SubmissionReadiness $readiness): StreamedResponse
    {
        Gate::authorize('view', $procurementCase);

        abort_if($procurementCase->status->isVendorEditable() && ! $readiness->evaluate($procurementCase)->isReady(), 403,
            'Export is available once nothing is left to fix.');

        $letter = RequestLetter::for($procurementCase) ?? abort(404);
        [$bytes, $format, $type] = self::EXPORT_AS_WORD
            ? [$letter->docx(), 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
            : [$letter->pdf(withDocuments: false), 'pdf', 'application/pdf'];
        $letter->recordExport($request->user(), RequestLetter::VENDOR, $format);

        return response()->streamDownload(fn () => print ($bytes), $letter->filename($format), [
            'Content-Type' => $type,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function staff(Request $request, ProcurementCase $procurementCase): StreamedResponse
    {
        return $this->export($request, $procurementCase, RequestLetter::STAFF);
    }

    private function export(Request $request, ProcurementCase $case, string $audience): StreamedResponse
    {
        Gate::authorize('view', $case);

        $letter = RequestLetter::for($case) ?? abort(404);
        // Kyle, 2026-12-14: the vendor's copy is the application form only; staff keep the documents appended.
        $bytes = $letter->pdf(withDocuments: $audience === RequestLetter::STAFF);
        $letter->recordExport($request->user(), $audience);

        return response()->streamDownload(fn () => print ($bytes), $letter->filename(), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
