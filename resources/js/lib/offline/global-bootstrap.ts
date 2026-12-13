import { subscribeNativeAppState } from './app-lifecycle';
import { restoreQueue } from './queue';
import { startReplayScheduler } from './replay';
import { sendQueuedItemOverHttp } from './send';

let stopScheduler: (() => void) | null = null;

export function startGlobalOfflineSync(): void {
    if (stopScheduler) {
        return;
    }

    void restoreQueue().catch(() => undefined);

    stopScheduler = startReplayScheduler({
        send: sendQueuedItemOverHttp,
        subscribeAppState: subscribeNativeAppState,
    });
}
