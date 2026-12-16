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
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isVendor() && $user->org_id !== null, 403);

        $validator = Validator::make($request->query(), [
            'show' => ['nullable', 'string', Rule::in(array_keys(VendorHistory::FILTERS))],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // A bad filter is reported, never silently ignored (as on Notifications).
        if ($validator->fails()) {
            return to_route('history.index')->withErrors($validator);
        }

        $show = $validator->validated()['show'] ?? 'all';
        $counts = VendorHistory::counts($user);
        $page = VendorHistory::page($user, $show, $counts[$show]);

        return Inertia::render('history/index', [
            'chips' => collect(VendorHistory::FILTERS)->map(fn (string $label, string $key) => [
                'key' => $key,
                'label' => $label,
                'count' => $counts[$key],
                'href' => route('history.index', $key === 'all' ? [] : ['show' => $key], false),
                'active' => $key === $show,
            ])->values()->all(),
            'show' => $show,
            'history' => [
                'days' => VendorHistory::days($page->getCollection()),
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
