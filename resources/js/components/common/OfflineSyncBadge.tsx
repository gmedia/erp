'use client';

import { Badge } from '@/components/ui/badge';
import { useOptionalTranslation } from '@/contexts/i18n-context';
import { OFFLINE_QUEUE_CHANGED_EVENT } from '@/hooks/useOfflineMutation';
import { getOfflineNamespace } from '@/lib/offline/db';
import {
    summarizeSyncState,
    type OfflineSyncState,
} from '@/lib/offline/operations';
import { listQueueRecords } from '@/lib/offline/queue';
import { subscribeReplay } from '@/lib/offline/replay';
import {
    isOfflineNamespaceMissingError,
    isSameOfflineNamespace,
    subscribeOfflineNamespaceChanged,
} from '@/lib/offline/session';
import { translateOr } from '@/utils/i18nFallback';
import { useEffect, useState } from 'react';

const VARIANT: Record<
    Exclude<OfflineSyncState, 'none'>,
    'warning' | 'destructive-soft'
> = {
    pending: 'warning',
    conflict: 'destructive-soft',
    failed: 'destructive-soft',
};

const FALLBACK: Record<Exclude<OfflineSyncState, 'none'>, string> = {
    pending: 'Waiting to sync',
    conflict: 'Conflict',
    failed: 'Sync failed',
};

export function OfflineSyncBadge({ url }: { url: string }) {
    const { t } = useOptionalTranslation();
    const [state, setState] = useState<OfflineSyncState>('none');

    useEffect(() => {
        let active = true;
        let requestSeq = 0;

        const refresh = () => {
            const seq = ++requestSeq;
            const ns = getOfflineNamespace();
            if (!ns) {
                if (active) {
                    setState('none');
                }
                return;
            }

            void listQueueRecords()
                .then((records) => {
                    if (
                        !active ||
                        seq !== requestSeq ||
                        !isSameOfflineNamespace(getOfflineNamespace(), ns)
                    ) {
                        return;
                    }
                    setState(summarizeSyncState(records, url));
                })
                .catch((error: unknown) => {
                    if (!active || seq !== requestSeq) {
                        return;
                    }
                    if (isOfflineNamespaceMissingError(error)) {
                        setState('none');
                        return;
                    }
                    console.warn('Failed to read offline queue state', error);
                });
        };

        refresh();
        const unsubscribe = subscribeReplay((event) => {
            if (event.type === 'flush-end') {
                refresh();
            }
        });
        const onQueueChanged = () => refresh();
        window.addEventListener(OFFLINE_QUEUE_CHANGED_EVENT, onQueueChanged);
        const unsubscribeNamespace = subscribeOfflineNamespaceChanged(refresh);

        return () => {
            active = false;
            unsubscribe();
            window.removeEventListener(
                OFFLINE_QUEUE_CHANGED_EVENT,
                onQueueChanged,
            );
            unsubscribeNamespace();
        };
    }, [url]);

    if (state === 'none') {
        return null;
    }

    return (
        <Badge variant={VARIANT[state]}>
            {translateOr(t, `offline.sync.${state}`, FALLBACK[state])}
        </Badge>
    );
}
