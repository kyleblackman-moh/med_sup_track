<?php

namespace App\Http\Controllers;

use App\Http\Resources\Requests\VendorHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-16: "History" in the vendor's sidebar: everything their
 * organisation did, the notifications they received and the applications
 * completed (VendorHistory). Read only. The route requires case.submit (403
 * otherwise); the rows are the user's own organisation's and own bell's.
 */
class VendorHistoryController extends Controller
{
    private const SEARCH_MAX = 100;

    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isVendor() && $user->org_id !== null, 403);

        $validator = Validator::make($request->query(), [
            'show' => ['nullable', 'string', Rule::in([...array_keys(VendorHistory::KINDS), ...array_keys(VendorHistory::TOPICS)])],
            'app' => ['nullable', 'string', 'ulid'],
            'q' => ['nullable', 'string', 'max:'.self::SEARCH_MAX],
            'grouped' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // A bad filter is reported, never silently ignored (as on Notifications).
        if ($validator->fails()) {
            return to_route('history.index')->withErrors($validator);
        }

        $input = $validator->validated();
        $show = $input['show'] ?? 'all';
        $app = isset($input['app']) ? strtolower($input['app']) : null;
        $search = trim($input['q'] ?? '');
        $grouped = (bool) ($input['grouped'] ?? true);

        $history = new VendorHistory($user, $show, $app, $search, $grouped);
        abort_if($app !== null && ! $history->knowsCase($app), 404);

        $counts = $history->counts();
        $page = $history->page($counts['rows'][$show]);

        // A link to this page with the other filters kept; page 1 again.
        $href = fn (array $change) => route('history.index', array_filter(
            [...['show' => $show, 'app' => $app, 'q' => $search, 'grouped' => $grouped ? null : '0'], ...$change],
            fn (?string $value, string $key) => $value !== null && $value !== '' && ! ($key === 'show' && $value === 'all'),
            ARRAY_FILTER_USE_BOTH,
        ), false);
        $chips = fn (array $filters, string $active) => collect($filters)->map(fn (string $label, string $key) => [
            'key' => $key,
            'label' => $label,
            'count' => $counts['events'][$key],
            'href' => $href(['show' => $key]),
            'active' => $key === $active,
        ])->values()->all();
        // "All Event Types" takes a type off again, and keeps the tab when only a tab is chosen.
        $tab = isset(VendorHistory::KINDS[$show]) ? $show : 'all';

        return Inertia::render('history/index', [
            'filters' => ['show' => $show, 'app' => $app, 'q' => $search, 'grouped' => $grouped],
            'searchMax' => self::SEARCH_MAX,
            'chips' => $chips(VendorHistory::KINDS, VendorHistory::kindOf($show)),
            'topics' => [
                ['key' => 'all', 'label' => 'All Event Types', 'count' => $counts['events'][$tab], 'href' => $href(['show' => $tab]), 'active' => $tab === $show],
                ...$chips(VendorHistory::TOPICS, $show),
            ],
            'allApplications' => [
                'href' => $href(['app' => null]),
                'count' => $app === null ? $counts['events'][$show] : $history->allApplicationsCount(),
            ],
            'applications' => array_map(
                fn (array $a) => [...$a, 'href' => $href(['app' => $a['id']]), 'active' => $a['id'] === $app],
                $history->applications(),
            ),
            'history' => [
                'days' => VendorHistory::days($page->getCollection()),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'events' => (int) $page->getCollection()->sum('times'),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
        ]);
    }
}
