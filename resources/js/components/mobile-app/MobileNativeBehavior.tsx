import { PullToRefreshIndicator } from '@/components/common/PullToRefreshIndicator';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePullToRefreshQueries } from '@/hooks/usePullToRefresh';
import { registerAndroidBackButton } from '@/lib/android-back-button';
import { registerDeepLinkHandler } from '@/lib/deep-link';
import { Capacitor } from '@capacitor/core';
import { useEffect } from 'react';
import { useNavigate } from 'react-router-dom';

/**
 * Mounts native-only behaviour: the Android hardware Back button, deep links
 * (`appUrlOpen`), and pull-to-refresh (native app or mobile viewport).
 * Renders nothing on desktop.
 */
export function MobileNativeBehavior() {
    const isMobile = useIsMobile();
    const isNative = Capacitor.isNativePlatform();
    const enabled = isNative || isMobile;
    const { state, distance } = usePullToRefreshQueries(enabled);
    const navigate = useNavigate();

    useEffect(() => {
        if (!isNative) {
            return undefined;
        }

        let backCleanup: (() => void) | undefined;
        let deepLinkCleanup: (() => void) | undefined;
        let cancelled = false;

        void registerAndroidBackButton().then((unregister) => {
            if (cancelled) {
                unregister();

                return;
            }

            backCleanup = unregister;
        });

        void registerDeepLinkHandler((path) => navigate(path)).then(
            (unregister) => {
                if (cancelled) {
                    unregister();

                    return;
                }

                deepLinkCleanup = unregister;
            },
        );

        return () => {
            cancelled = true;
            backCleanup?.();
            deepLinkCleanup?.();
        };
    }, [isNative, navigate]);

    if (!enabled) {
        return null;
    }

    return <PullToRefreshIndicator state={state} distance={distance} />;
}
