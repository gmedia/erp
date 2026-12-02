import { App } from '@capacitor/app';
import { Capacitor } from '@capacitor/core';

/** Marks a dialog/sheet that must not be dismissed by the Back button (e.g. while uploading). */
export const BACK_LOCKED_ATTR = 'data-back-locked';

const OPEN_LAYER_SELECTOR =
    '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]';

/** Radix sets `data-state` on dialogs; the Escape key closes the topmost one only. */
export function findTopmostOpenLayer(doc: Document): HTMLElement | null {
    const layers = Array.from(
        doc.querySelectorAll<HTMLElement>(OPEN_LAYER_SELECTOR),
    );

    return layers.at(-1) ?? null;
}

export type BackAction = 'close-layer' | 'blocked' | 'history-back' | 'exit';

/**
 * Pure decision for the Android Back button.
 * - an open dialog/sheet is closed first, unless it is locked (busy);
 * - otherwise go back one in-app history entry (React Router stores `idx`);
 * - on the first entry of the app, exit the application.
 */
export function decideBackAction(input: {
    topLayer: HTMLElement | null;
    historyIndex: number | null;
}): BackAction {
    if (input.topLayer) {
        return input.topLayer.hasAttribute(BACK_LOCKED_ATTR)
            ? 'blocked'
            : 'close-layer';
    }

    if (input.historyIndex !== null && input.historyIndex > 0) {
        return 'history-back';
    }

    return 'exit';
}

function currentHistoryIndex(): number | null {
    const idx = (window.history.state as { idx?: unknown } | null)?.idx;

    return typeof idx === 'number' ? idx : null;
}

/**
 * Registers the Android hardware Back handler. No-op outside the native app,
 * so the web bundle keeps its normal browser behaviour.
 * Returns a cleanup function.
 */
export async function registerAndroidBackButton(): Promise<() => void> {
    if (!Capacitor.isNativePlatform()) {
        return () => undefined;
    }

    const handle = await App.addListener('backButton', () => {
        const action = decideBackAction({
            topLayer: findTopmostOpenLayer(document),
            historyIndex: currentHistoryIndex(),
        });

        if (action === 'close-layer') {
            // Radix closes the topmost layer on Escape; this keeps the
            // dismiss path identical to a keyboard close.
            document.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key: 'Escape',
                    bubbles: true,
                }),
            );

            return;
        }

        if (action === 'blocked') {
            return;
        }

        if (action === 'history-back') {
            window.history.back();

            return;
        }

        void App.exitApp();
    });

    return () => {
        void handle.remove();
    };
}
