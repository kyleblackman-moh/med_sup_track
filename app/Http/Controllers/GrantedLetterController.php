<?php

namespace App\Http\Controllers;

use App\Enums\CaseStatus;
use App\Http\Resources\Requests\RequestSummaryResource;
use App\Models\ProcurementCase;
use App\Workflow\ActionOwner;
use App\Workflow\Sends\CaseSends;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-11: "Non Objection Granted Letter", the vendor's applications
 * that have their letter, the latest letter first. Read only: View opens the
 * request and Download is documents.download, which authorises itself.
 *
 * The route requires case.submit (403 otherwise); ProcurementCase's global
 * scope keeps a vendor to its own organisation.
 */
class GrantedLetterController extends Controller
{
    public const PER_PAGE = RequestController::PER_PAGE;

    public function __invoke(Request $request): Response
    {
        $page = ActionOwner::withOpenVendorQuery(ProcurementCase::query())
            ->with(['procurementType', 'requisition'])
            ->whereIn('cases.status', [CaseStatus::LETTER_ISSUED->value, CaseStatus::CLOSED->value])
            ->whereNotNull('cases.letter_date')
            ->orderByDesc('cases.letter_date')
            ->orderByDesc('cases.id')
            ->paginate(self::PER_PAGE);

        return Inertia::render('letters/index', [
            'letters' => [
                'data' => $page->getCollection()->map(fn (ProcurementCase $case) => [
                    ...RequestSummaryResource::fields($case, $request->user()),
                    // The same parts the request page shows: never who recorded it or when.
                    'letter' => [
                        'date_label' => $case->letter_date->format('j M Y'),
                        'reference' => $case->letter_reference,
                        'document_id' => CaseSends::issuedLetter($case)?->id,
                    ],
                ])->values()->all(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
        ]);
    }
}
