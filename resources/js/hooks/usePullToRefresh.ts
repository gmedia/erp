import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';

export const PULL_TO_REFRESH_THRESHOLD_PX = 72;
const MAX_PULL_PX = 120;
const RESISTANCE = 0.5;

export type PullState = 'idle' | 'pulling' | 'ready' | 'refreshing';

interface PullToRefreshResult {
    state: PullState;
    distance: number;
}

/**
 * Finds the nearest scrollable ancestor of `target` that is currently
 * scrolled away from the top. A touch that starts inside such a region
 * (table, dialog, code block) must keep its normal scroll behaviour.
 */
function hasScrolledAncestor(target: EventTarget | null): boolean {
    let node = target instanceof Element ? target : null;

    while (node && node !== document.body) {
        if (node.scrollTop > 0) {
            return true;
        }

        node = node.parentElement;
    }

    return false;
}

/**
 * Pull-to-refresh for the page scroller (window). Fires `onRefresh` once per
 * pull that starts at the top and passes the threshold. Only active when
 * `enabled` is true (native app or mobile viewport), so desktop and normal
 * scrolling are never affected.
 */
export function usePullToRefresh(
    onRefresh: () => Promise<unknown> | unknown,
    enabled: boolean,
): PullToRefreshResult {
    const [state, setState] = useState<PullState>('idle');
    const [distance, setDistance] = useState(0);
    const startYRef = useRef<number | null>(null);
    const pullRef = useRef(0);
    const refreshRef = useRef(onRefresh);

    useEffect(() => {
        refreshRef.current = onRefresh;
    }, [onRefresh]);

    useEffect(() => {
        if (!enabled) {
            return;
        }

        const reset = () => {
            startYRef.current = null;
            pullRef.current = 0;
            setDistance(0);
        };

        const onTouchStart = (event: TouchEvent) => {
            if (window.scrollY > 0 || hasScrolledAncestor(event.target)) {
                startYRef.current = null;

                return;
            }

            startYRef.current = event.touches[0]?.clientY ?? null;
        };

        const onTouchMove = (event: TouchEvent) => {
            if (startYRef.current === null) {
                return;
            }

            const delta = (event.touches[0]?.clientY ?? 0) - startYRef.current;

            if (delta <= 0) {
                pullRef.current = 0;
                setDistance(0);
                setState('idle');

                return;
            }

            const pulled = Math.min(delta * RESISTANCE, MAX_PULL_PX);

            pullRef.current = pulled;
            setDistance(pulled);
            setState(
                pulled >= PULL_TO_REFRESH_THRESHOLD_PX ? 'ready' : 'pulling',
            );
        };

        const onTouchEnd = async () => {
            const shouldRefresh =
                pullRef.current >= PULL_TO_REFRESH_THRESHOLD_PX;

            startYRef.current = null;

            if (!shouldRefresh) {
                reset();
                setState('idle');

                return;
            }

            setState('refreshing');
            setDistance(PULL_TO_REFRESH_THRESHOLD_PX);

            try {
                await refreshRef.current();
            } finally {
                reset();
                setState('idle');
            }
        };

        const onTouchCancel = () => {
            reset();
            setState('idle');
        };

        window.addEventListener('touchstart', onTouchStart, { passive: true });
        window.addEventListener('touchmove', onTouchMove, { passive: true });
        window.addEventListener('touchend', onTouchEnd);
        window.addEventListener('touchcancel', onTouchCancel);

        return () => {
            window.removeEventListener('touchstart', onTouchStart);
            window.removeEventListener('touchmove', onTouchMove);
            window.removeEventListener('touchend', onTouchEnd);
            window.removeEventListener('touchcancel', onTouchCancel);
        };
    }, [enabled]);

    return { state, distance };
}

/**
 * Convenience wrapper: refetches every active query on the page.
 */
export function usePullToRefreshQueries(
    enabled: boolean,
): PullToRefreshResult {
    const queryClient = useQueryClient();

    return usePullToRefresh(
        () => queryClient.invalidateQueries({ type: 'active' }),
        enabled,
    );
}
