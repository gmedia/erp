import { PullToRefreshIndicator } from '@/components/common/PullToRefreshIndicator';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePullToRefreshQueries } from '@/hooks/usePullToRefresh';
import { registerAndroidBackButton } from '@/lib/android-back-button';
import { Capacitor } from '@capacitor/core';
import { useEffect } from 'react';

/**
 * Mounts native-only behaviour: the Android hardware Back button and
 * pull-to-refresh (native app or mobile viewport). Renders nothing on desktop.
 */
export function MobileNativeBehavior() {
    const isMobile = useIsMobile();
    const isNative = Capacitor.isNativePlatform();
    const enabled = isNative || isMobile;
    const { state, distance } = usePullToRefreshQueries(enabled);

    useEffect(() => {
        if (!isNative) {
            return undefined;
        }

        let cleanup: (() => void) | undefined;
        let cancelled = false;

        void registerAndroidBackButton().then((unregister) => {
            if (cancelled) {
                unregister();

                return;
            }

            cleanup = unregister;
        });

        return () => {
            cancelled = true;
            cleanup?.();
        };
    }, [isNative]);

    if (!enabled) {
        return null;
    }

    return <PullToRefreshIndicator state={state} distance={distance} />;
}
