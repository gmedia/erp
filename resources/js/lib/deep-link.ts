import { App } from '@capacitor/app';
import { Capacitor } from '@capacitor/core';

const VEHICLE_LOAN_PATHS = [
    '/vehicle-loans/request',
    '/vehicle-loans/pickup',
    '/vehicle-loans/return',
    '/vehicle-loans/security',
] as const;

/** Crockford base32 26 karakter: satu-satunya nilai ULID yang boleh masuk path. */
const ULID_PATTERN = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

export function resolveDeepLinkPath(url: string): string | null {
    let parsed: URL;

    try {
        parsed = new URL(url);
    } catch {
        return null;
    }

    // Deep link custom scheme: host = segmen pertama (`vehicle-loans` / `assets`).
    const host = parsed.host;
    const segments = [host, ...parsed.pathname.split('/')].filter(Boolean);
    const [kind, value] = segments;

    if (kind === 'vehicle-loans' && segments.length === 2) {
        const path = `/vehicle-loans/${value}`;

        return (VEHICLE_LOAN_PATHS as readonly string[]).includes(path)
            ? path
            : null;
    }

    if (
        kind === 'assets' &&
        segments.length === 2 &&
        value !== undefined &&
        ULID_PATTERN.test(value)
    ) {
        return `/assets/${value}`;
    }

    return null;
}

export async function registerDeepLinkHandler(
    navigate: (path: string) => void,
): Promise<() => void> {
    if (!Capacitor.isNativePlatform()) {
        return () => undefined;
    }

    const handle = await App.addListener('appUrlOpen', (event) => {
        const path = resolveDeepLinkPath(event.url);

        if (path) {
            navigate(path);
        }
    });

    return () => {
        void handle.remove();
    };
}
