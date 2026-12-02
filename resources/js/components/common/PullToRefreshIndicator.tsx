import { useTranslation } from '@/contexts/i18n-context';
import { type PullState } from '@/hooks/usePullToRefresh';
import { Loader2, RefreshCw } from 'lucide-react';

interface PullToRefreshIndicatorProps {
    state: PullState;
    distance: number;
}

/**
 * Pull-to-refresh feedback: an icon that rotates with the pull distance,
 * and a label that changes once the threshold is reached.
 */
export function PullToRefreshIndicator({
    state,
    distance,
}: Readonly<PullToRefreshIndicatorProps>) {
    const { t } = useTranslation();

    if (state === 'idle') {
        return null;
    }

    const label =
        state === 'refreshing'
            ? t('pull_to_refresh.refreshing')
            : state === 'ready'
              ? t('pull_to_refresh.release')
              : t('pull_to_refresh.pull');

    const isBusy = state === 'refreshing';

    return (
        <div
            data-testid="pull-to-refresh-indicator"
            data-state={state}
            role="status"
            aria-live="polite"
            className={
                'pointer-events-none fixed inset-x-0 z-40 flex justify-center ' +
                'top-[var(--safe-area-top)]'
            }
            style={{ transform: `translateY(${distance}px)` }}
        >
            <div
                className={
                    'flex items-center bg-background text-muted-foreground ' +
                    'gap-2 rounded-full border px-3 py-1.5 text-xs shadow-md'
                }
            >
                {isBusy ? (
                    <Loader2 className="size-4 animate-spin" aria-hidden />
                ) : (
                    <RefreshCw
                        className="size-4"
                        aria-hidden
                        style={{
                            transform: `rotate(${Math.round(distance * 3)}deg)`,
                        }}
                    />
                )}
                <span>{label}</span>
            </div>
        </div>
    );
}
