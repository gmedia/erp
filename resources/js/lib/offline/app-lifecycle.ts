import { App } from '@capacitor/app';
import { Capacitor } from '@capacitor/core';

/**
 * Berlangganan perubahan status aplikasi native (foreground/background). Di web tidak ada
 * event ini, sehingga fungsi mengembalikan no-op. Dipakai scheduler untuk flush saat app
 * di-pause agar mutasi tertunda tidak tertinggal di memori.
 */
export function subscribeNativeAppState(
    onChange: (isActive: boolean) => void,
): () => void {
    if (!Capacitor.isNativePlatform()) {
        return () => undefined;
    }

    let removed = false;
    const handlePromise = App.addListener('appStateChange', (state) => {
        onChange(state.isActive);
    });

    return () => {
        if (removed) {
            return;
        }
        removed = true;
        void handlePromise.then((handle) => handle.remove());
    };
}
