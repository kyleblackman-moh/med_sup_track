<?php

namespace App\Http\Support;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kyle, 2026-12-13: "when different tabs or pages are being rendered it
 * should be seamless ... done in the backend with Inertia". A page with tabs
 * keeps the open tab in ?tab=; choosing a tab is an Inertia partial visit
 * (only: ['tab'], same component), so the server knows the tab and the
 * address and history stay Inertia's. Such a visit asks for the tab alone,
 * so the controller answers it with just that (after its own authorisation)
 * instead of building the whole page again.
 */
final class InertiaTab
{
    public const PROP = 'tab';

    /** The ?tab= asked for: a short lowercase id, else null (the page then opens its first tab). */
    public static function requested(Request $request): ?string
    {
        $tab = $request->query(self::PROP);

        return is_string($tab) && preg_match('/^[a-z_]{1,30}$/', $tab) === 1 ? $tab : null;
    }

    /** An Inertia partial visit to $component asking for the tab only. */
    public static function isTabVisit(Request $request, string $component): bool
    {
        return $request->header('X-Inertia') !== null
            && $request->header('X-Inertia-Partial-Component') === $component
            && $request->header('X-Inertia-Partial-Data') === self::PROP;
    }

    /**
     * The props a partial visit to $component asks for, when they are all among $known; else none, and the
     * controller builds the whole page (Inertia then sends what was asked).
     *
     * @param  list<string>  $known
     * @return list<string>
     */
    public static function partsAsked(Request $request, string $component, array $known): array
    {
        if ($request->header('X-Inertia') === null || $request->header('X-Inertia-Partial-Component') !== $component) {
            return [];
        }

        $asked = array_values(array_filter(explode(',', (string) $request->header('X-Inertia-Partial-Data'))));

        return array_diff($asked, $known) === [] ? $asked : [];
    }

    /** The answer to a tab visit: the same page with only the tab. */
    public static function render(Request $request, string $component): Response
    {
        return Inertia::render($component, [self::PROP => self::requested($request)]);
    }
}
