import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

interface Options {
    /** The list's URL, without the query. */
    url: string;
    /** The search the server applied (from the page props), so the box follows back/forward. */
    applied: string;
    /** The card filter the server applied ("" for none). */
    appliedGroup?: string;
    /** Props to reload: the list and its filters only. */
    only: string[];
    /** The URL parameter that carries the search. */
    param?: string;
    /** DASH-1: the URL parameter that carries the card or chip filter. */
    groupParam?: string;
    delayMs?: number;
    maxLength?: number;
}

type CancelToken = { cancel: () => void };

/** A visit slower than this shows the page's searching state. */
const SLOW_MS = 400;

/**
 * A search box that filters through the server as you type (UI-3, tuned in
 * UI-4): trimmed, cut to maxLength, debounced, kept in the URL with the card
 * filter (`group`). Each visit is a partial reload of `only`, with the page
 * state and scroll preserved and the history entry replaced; a newer visit
 * cancels the one in flight.
 *
 * Kyle, 2026-12-07 ("the page keeps loading for every letter"): the search is
 * still the server's, but it waits 350 ms after the last key, shows no
 * progress bar, and `searching` turns true only when a visit takes longer
 * than SLOW_MS, so a quick search changes the rows and nothing else.
 */
export function useLiveSearch({ url, applied, appliedGroup = '', only, param = 'q', groupParam = 'group', delayMs = 350, maxLength = 100 }: Options) {
    const [value, setValue] = useState(applied);
    const [searching, setSearching] = useState(false);
    const onlyKey = only.join(',');
    const sent = useRef(applied);
    const group = useRef(appliedGroup);
    const inFlight = useRef<CancelToken | null>(null);
    const slowTimer = useRef<number | undefined>(undefined);

    useEffect(() => () => window.clearTimeout(slowTimer.current), []);

    // The server's value replaces the box only when it is not the search this
    // hook sent (back/forward, or a search the server changed). Kyle, 2026-12-14:
    // a result arriving while the user keeps typing no longer erases letters.
    useEffect(() => {
        if (applied === sent.current) return;
        sent.current = applied;
        setValue(applied);
    }, [applied]);

    useEffect(() => {
        group.current = appliedGroup;
    }, [appliedGroup]);

    const visit = useCallback(
        (query: string, nextGroup: string) => {
            inFlight.current?.cancel();
            sent.current = query;
            group.current = nextGroup;

            const params: Record<string, string> = {};
            if (query !== '') params[param] = query;
            if (nextGroup !== '') params[groupParam] = nextGroup;

            router.get(url, params, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                showProgress: false,
                only: onlyKey.split(','),
                onCancelToken: (token) => {
                    inFlight.current = token;
                },
                onStart: () => {
                    window.clearTimeout(slowTimer.current);
                    slowTimer.current = window.setTimeout(() => setSearching(true), SLOW_MS);
                },
                onFinish: () => {
                    inFlight.current = null;
                    window.clearTimeout(slowTimer.current);
                    setSearching(false);
                },
            });
        },
        [url, param, groupParam, onlyKey],
    );

    useEffect(() => {
        const query = value.trim().slice(0, maxLength);
        if (query === sent.current) {
            return;
        }
        const timer = window.setTimeout(() => visit(query, group.current), delayMs);

        return () => window.clearTimeout(timer);
    }, [value, delayMs, maxLength, visit]);

    /** Applies a card filter at once with the current search; the same group again clears it. */
    const toggleGroup = useCallback(
        (next: string) => visit(value.trim().slice(0, maxLength), group.current === next ? '' : next),
        [value, maxLength, visit],
    );

    return { value, setValue, searching, toggleGroup };
}
