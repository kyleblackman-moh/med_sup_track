<?php

namespace App\Policies;

use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use App\Models\Scopes\VisibleToUserScope;
use App\Models\User;
use App\Support\CaseMemo;
use Illuminate\Database\Eloquent\Builder;

/**
 * The two database checks behind CasePolicy, for one case or a list: may the
 * user see it (VisibleToUserScope), and does the user hold an active
 * assignment on it. One definition of each, so a list and a case page agree.
 *
 * load() answers both for a whole list in two queries; CasePolicy then reads
 * them for those case objects only (CaseMemo). Every other case is still
 * checked in the database each time.
 */
final class CaseAccess
{
    private const CHUNK = 500;

    /** @param iterable<ProcurementCase> $cases */
    public static function load(User $user, iterable $cases, bool $assignments = true): void
    {
        foreach (collect($cases)->filter(fn (ProcurementCase $c) => $c->exists)->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->map(fn (ProcurementCase $c) => (string) $c->getKey())->values()->all();
            $visible = self::keys(self::visibleCases($user)->whereIn('cases.id', $ids)->pluck('cases.id')->all());
            $active = $assignments
                ? self::keys(self::activeAssignments($user)->whereIn('case_id', $ids)->distinct()->pluck('case_id')->all())
                : [];

            foreach ($chunk as $case) {
                $id = strtolower((string) $case->getKey());
                CaseMemo::put($case, self::key('visible', $user), isset($visible[$id]));
                if ($assignments) {
                    CaseMemo::put($case, self::key('active', $user), isset($active[$id]));
                }
            }
        }
    }

    public static function visible(User $user, ProcurementCase $case): bool
    {
        return $case->exists && CaseMemo::get($case, self::key('visible', $user),
            fn () => self::visibleCases($user)->whereKey($case->getKey())->exists());
    }

    /** An assignment to the user, or a pool row of one of their roles, neither completed nor cancelled. */
    public static function assigned(User $user, ProcurementCase $case): bool
    {
        return CaseMemo::get($case, self::key('active', $user),
            fn () => self::activeAssignments($user)->where('case_id', $case->getKey())->exists());
    }

    /** The cases $user may see. @return Builder<ProcurementCase> */
    public static function visibleCases(User $user): Builder
    {
        $query = ProcurementCase::withoutGlobalScopes();
        (new VisibleToUserScope)->applyFor($query, $user);

        return $query;
    }

    /** @return Builder<CaseAssignment> */
    public static function activeAssignments(User $user): Builder
    {
        $roles = $user->getRoleNames()->all();

        return CaseAssignment::query()
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->where(function (Builder $w) use ($user, $roles) {
                $w->where('user_id', $user->id);

                if ($roles !== []) {
                    $w->orWhere(fn (Builder $pool) => $pool->whereNull('user_id')->whereIn('role', $roles));
                }
            });
    }

    private static function key(string $what, User $user): string
    {
        return $what.':'.$user->getKey();
    }

    /** @return array<string, int> */
    private static function keys(array $ids): array
    {
        return array_flip(array_map(fn ($id) => strtolower((string) $id), $ids));
    }
}
