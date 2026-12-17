import { type SharedData } from '@/types';
import { router } from '@inertiajs/react';

type Loaders = Record<string, () => Promise<unknown>>;

/** The page files behind the menu items this user has (the server's flags), and the pages they open from them. */
function pagesFor({ auth, can, nav }: SharedData): string[] {
    if (!auth?.user) {
        return [];
    }

    return [
        ...(nav?.dashboard ? ['dashboard'] : []),
        ...(can?.requests ? ['requests/index', 'requests/show', 'requests/ad-hoc/edit', 'requests/review'] : []),
        ...(nav?.cases ? ['cases/index'] : []),
        ...(nav?.cases || nav?.dashboard ? ['cases/show'] : []),
        ...(nav?.queue ? ['queue/index'] : []),
        ...(nav?.queries ? ['queries/index'] : []),
        ...(nav?.letters ? ['letters/index'] : []),
        ...(nav?.history ? ['history/index'] : []),
        ...(nav?.analytics ? ['analytics'] : []),
        ...(nav?.audit_url ? ['audit/index'] : []),
        ...(nav?.users ? ['admin/users/index', 'admin/users/create', 'admin/users/show', 'admin/roles/index'] : []),
        ...(nav?.act_as ? ['admin/act-as/index'] : []),
        ...(nav?.it_health ? ['admin/health'] : []),
        'notifications/index',
    ];
}

/**
 * Kyle, 2026-12-16 (speed stage 4): once a page is open and the browser is idle, fetch the code of the
 * other pages this user can open, one at a time, so the first visit to each does not wait for it. The
 * code only: no page data, and nothing for a page that is not in their menu. Off when the browser asks to save data.
 */
export function preloadPages(loaders: Loaders): void {
    const done = new Set<string>();
    const saveData = (navigator as { connection?: { saveData?: boolean } }).connection?.saveData === true;
    if (saveData) {
        return;
    }

    const whenIdle = (run: () => void) =>
        typeof window.requestIdleCallback === 'function' ? window.requestIdleCallback(run, { timeout: 5000 }) : window.setTimeout(run, 1000);

    const next = (queue: string[]) => {
        const name = queue.find((page) => !done.has(page));
        if (name === undefined) {
            return;
        }
        done.add(name);
        // A file that does not load is tried again by the visit itself.
        void Promise.resolve(loaders[`./pages/${name}.tsx`]?.())
            .catch(() => undefined)
            .then(() => whenIdle(() => next(queue)));
    };

    router.on('navigate', (event) => {
        const queue = pagesFor(event.detail.page.props as unknown as SharedData);
        whenIdle(() => next(queue));
    });
}
