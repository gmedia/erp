'use client';

import { Badge } from '@/components/ui/badge';
import { useOptionalTranslation } from '@/contexts/i18n-context';
import { OFFLINE_QUEUE_CHANGED_EVENT } from '@/hooks/useOfflineMutation';
import {
    summarizeSyncState,
    type OfflineSyncState,
} from '@/lib/offline/operations';
import { listQueueRecords } from '@/lib/offline/queue';
import { subscribeReplay } from '@/lib/offline/replay';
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

        const refresh = () => {
            void listQueueRecords().then((records) => {
                if (active) {
                    setState(summarizeSyncState(records, url));
                }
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

        return () => {
            active = false;
            unsubscribe();
            window.removeEventListener(
                OFFLINE_QUEUE_CHANGED_EVENT,
                onQueueChanged,
            );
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
