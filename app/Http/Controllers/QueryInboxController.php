<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use App\Queries\QueryAccess;
use App\Queries\QueryInbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * QUERIES-1: the sidebar's Queries page. The queries waiting on the signed-in
 * user (to forward or to answer), oldest first, then (Kyle, 2026-12-11) the ones
 * awaiting a response or responded to, newest first, each linking to the place it is
 * answered: the case's Queries tab for staff, the request page for vendors.
 * Only rows QueryInbox finds for this user; nothing else of any case.
 * Filter (?filter=): all, answer, forward, awaiting or responded.
 */
class QueryInboxController extends Controller
{
    public const FILTERS = ['all', 'answer', 'forward', 'awaiting', 'responded'];

    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        // A missing permission is 403 (no case is involved).
        abort_unless(HandleInertiaRequests::queriesNav($user), 403);

        $validator = Validator::make($request->query(), [
            'filter' => ['nullable', 'string', Rule::in(self::FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        // A bad filter is reported, never silently ignored (as on the case list).
        if ($validator->fails()) {
            return to_route('queries.index')->withErrors($validator);
        }
        $filter = $validator->validated()['filter'] ?? 'all';

        $entries = QueryInbox::entries($user);
        $of = fn (string $step) => array_values(array_filter($entries, fn (array $e) => $e['step'] === $step));
        $groups = [
            'all' => $entries,
            'answer' => $of(QueryInbox::ANSWER),
            'forward' => $of(QueryInbox::FORWARD),
            'awaiting' => $of(QueryInbox::AWAITING),
            'responded' => $of(QueryInbox::RESPONDED),
        ];

        // Kyle, 2026-12-16: a page at a time; only its rows are worked out in full.
        $total = count($groups[$filter]);
        $last = max(1, (int) ceil($total / QueryInbox::PER_PAGE));
        $page = (int) ($validator->validated()['page'] ?? 1);
        $url = fn (int $n) => route('queries.index', array_filter(['filter' => $filter === 'all' ? null : $filter, 'page' => $n === 1 ? null : $n]), false);
        if ($page > $last) { // The last row of the last page was answered.
            return redirect($url($last));
        }
        $offset = ($page - 1) * QueryInbox::PER_PAGE;
        $rows = QueryInbox::rows($user, array_slice($groups[$filter], $offset, QueryInbox::PER_PAGE));

        return Inertia::render('queries/index', [
            'queries' => $rows,
            'page' => [
                'current' => $page,
                'last' => $last,
                'total' => $total,
                'from' => $rows === [] ? null : $offset + 1,
                'to' => $rows === [] ? null : $offset + count($rows),
                'prev_url' => $page > 1 ? $url($page - 1) : null,
                'next_url' => $page < $last ? $url($page + 1) : null,
            ],
            'filter' => $filter,
            'counts' => array_map(count(...), $groups),
            // Show/hide only: the To Forward filter is for the CMO's desk, Awaiting Response for staff.
            'forward_desk' => QueryAccess::isCmoDesk($user),
            'sends' => ! $user->isVendor(),
        ]);
    }
}
