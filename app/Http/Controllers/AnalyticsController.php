<?php

namespace App\Http\Controllers;

use App\Analytics\UnitDwell;
use App\Http\Resources\Dashboard\AnalyticsCharts;
use App\Http\Resources\Dashboard\DashboardView;
use App\Models\ProcurementType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ANALYTICS: charts and tracking for the CMO's office and the PS office
 * (case.view_all holders). The route authorises (viewStaffCases and
 * case.view_all), so everyone else gets 403. The props are closures, so a
 * partial reload computes only what it asks for.
 *
 * Kyle, 2026-12-03 (Group G): Time With Each Unit (UnitDwell), filtered by
 * the query string: from and to (submission dates, Y-m-d, Port of Spain) and
 * type (a procurement type id). The page reloads only unitDwell and
 * dwellFilters when the filters change.
 */
class AnalyticsController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => array_merge(['nullable', 'date_format:Y-m-d'], $request->filled('from') ? ['after_or_equal:from'] : []),
            'type' => ['nullable', 'integer', Rule::exists('procurement_types', 'id')],
        ], [
            'from.date_format' => 'Enter the from date as a date.',
            'to.date_format' => 'Enter the to date as a date.',
            'to.after_or_equal' => 'The to date must be on or after the from date.',
            'type.integer' => 'Choose a request type from the list.',
            'type.exists' => 'Choose a request type from the list.',
        ]);
        $filters = [
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'type' => isset($filters['type']) ? (int) $filters['type'] : null,
        ];

        return Inertia::render('analytics', [
            'stats' => fn () => DashboardView::stats($user),
            'pipeline' => fn () => DashboardView::pipeline($user),
            // Kyle, 2026-12-16 (speed stage 4): these read the most and grow with the history, so the page shows
            // first and asks for them after (Inertia deferred props).
            'charts' => Inertia::defer(fn () => AnalyticsCharts::for($user)),
            'unitDwell' => Inertia::defer(fn () => UnitDwell::for($user, $filters)),
            'dwellFilters' => $filters,
            'requestTypes' => fn () => ProcurementType::query()
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (ProcurementType $type) => ['id' => (int) $type->id, 'name' => $type->name])
                ->all(),
        ]);
    }
}
