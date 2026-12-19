<?php

namespace App\Support;

use App\Models\ProcurementCase;
use WeakMap;

/**
 * Answers loaded together for a list of cases (Kyle, 2026-12-16: the To Do and
 * Queries lists asked the database again for every row).
 *
 * An answer belongs to one loaded case object, never to a case id: the same
 * case loaded again (a route binding, a locked row in an action) starts empty
 * and is checked in the database as before. Entries go when the object does.
 */
final class CaseMemo
{
    /** @var WeakMap<ProcurementCase, array<string, mixed>>|null */
    private static ?WeakMap $known = null;

    public static function put(ProcurementCase $case, string $key, mixed $value): void
    {
        self::$known ??= new WeakMap;
        self::$known[$case] = [...(self::$known[$case] ?? []), $key => $value];
    }

    /**
     * The loaded answer, else $fallback's (which is not kept).
     *
     * @template T
     *
     * @param  callable(): T  $fallback
     * @return T
     */
    public static function get(ProcurementCase $case, string $key, callable $fallback): mixed
    {
        $values = self::$known === null ? [] : (self::$known[$case] ?? []);

        return array_key_exists($key, $values) ? $values[$key] : $fallback();
    }
}
