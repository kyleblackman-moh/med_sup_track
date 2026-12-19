<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\ScanStatus;
use App\Http\Resources\Cases\StaffCaseSummary;
use App\Models\CaseSend;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Workflow\ActionOwner;
use App\Workflow\Actions\RecordHardcopy;
use App\Workflow\ShortProcess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-11: "Applications in Queue". Every letter or vendor query
 * still waiting to be sent, the next one to go first, with the time it goes.
 * Read-only: Cancel posts to cases.send.cancel, which authorises itself and
 * leaves the case with the CMO, so it is back in their To Do.
 *
 * The route requires viewStaffCases and letter.issue (403 otherwise). Rows
 * follow their case (VisibleViaCaseScope).
 */
class SendQueueController extends Controller
{
    public const PER_PAGE = StaffCaseController::PER_PAGE;

    private const KINDS = [
        CaseSend::LETTER => 'Letter',
        CaseSend::QUERY => 'Vendor Query',
        CaseSend::REPLACEMENT => 'New Letter',
    ];

    public function __invoke(): Response|RedirectResponse
    {
        $page = self::waiting()
            ->with([
                'document:id,scan_status',
                'creator:id,name',
                'case' => fn ($q) => ActionOwner::withOpenVendorQuery($q->getQuery())->with(StaffCaseSummary::relations()),
            ])
            ->orderBy('due_at')->orderBy('id')
            ->paginate(self::PER_PAGE);

        // The last row of the last page was sent or cancelled.
        if ($page->isEmpty() && $page->currentPage() > 1) {
            return to_route('queue.index', $page->lastPage() > 1 ? ['page' => $page->lastPage()] : []);
        }

        $today = CarbonImmutable::now(StaffCaseSummary::TIMEZONE)->startOfDay();

        return Inertia::render('queue/index', [
            'sends' => [
                'data' => $page->getCollection()->map(fn (CaseSend $send) => self::row($send, $today))->values()->all(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
            // The countdown runs on the server's clock, not the computer's.
            'now' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        ]);
    }

    /** The sidebar item (display only; the route authorises itself). */
    public static function nav(?User $user): bool
    {
        return $user !== null && ShortProcess::on()
            && Gate::forUser($user)->allows('viewStaffCases', ProcurementCase::class)
            && $user->can(Permission::LetterIssue->value);
    }

    /** The sidebar badge. */
    public static function count(): int
    {
        return self::waiting()->count();
    }

    /** @return Builder<CaseSend> the waiting sends of the cases the signed-in user can see */
    private static function waiting(): Builder
    {
        return CaseSend::query()->waiting();
    }

    /** @return array<string, mixed> */
    private static function row(CaseSend $send, CarbonImmutable $today): array
    {
        return [
            ...StaffCaseSummary::fields($send->case, $today),
            'send' => [
                'id' => (string) $send->getKey(),
                'kind' => $send->kind,
                'kind_label' => self::KINDS[$send->kind],
                'due_at' => $send->due_at->copy()->utc()->toIso8601ZuluString(),
                'due_label' => $send->due_at->copy()->setTimezone(RecordHardcopy::TIMEZONE)->format('j M Y, g:i a'),
                'checking' => $send->document?->scan_status === ScanStatus::PENDING,
                'by' => $send->creator?->name,
            ],
        ];
    }
}
