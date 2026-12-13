'use client';

import { subscribeNativeAppState } from '@/lib/offline/app-lifecycle';
import { restoreQueue } from '@/lib/offline/queue';
import { startReplayScheduler } from '@/lib/offline/replay';
import { sendQueuedItemOverHttp } from '@/lib/offline/send';
import { useEffect } from 'react';

export function OfflineSyncBootstrap() {
    useEffect(() => {
        void restoreQueue().catch(() => undefined);

        return startReplayScheduler({
            send: sendQueuedItemOverHttp,
            subscribeAppState: subscribeNativeAppState,
        });
    }, []);

    return null;
}
