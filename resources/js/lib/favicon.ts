const MANAGED_FAVICON_ATTRIBUTE = 'data-app-favicon';

function appendIcon(href: string, type?: string, sizes?: string): void {
    const link = document.createElement('link');
    link.rel = 'icon';
    link.href = href;
    if (type) {
        link.type = type;
    }
    if (sizes) {
        link.sizes = sizes;
    }
    link.setAttribute(MANAGED_FAVICON_ATTRIBUTE, 'true');
    document.head.appendChild(link);
}

function withVersion(base: string, versionQuery: string): string {
    if (versionQuery === '') {
        return base;
    }

    return `${base}${base.includes('?') ? '&' : '?'}${versionQuery}`;
}

function inferIconType(url: string): string | undefined {
    const [pathWithoutQuery] = url.split('?');
    const [pathWithoutHash] = (pathWithoutQuery ?? '').split('#');
    const path = (pathWithoutHash ?? '').toLowerCase();

    if (path.endsWith('.svg')) {
        return 'image/svg+xml';
    }
    if (path.endsWith('.png')) {
        return 'image/png';
    }
    if (path.endsWith('.ico')) {
        return 'image/x-icon';
    }
    if (path.endsWith('.webp')) {
        return 'image/webp';
    }

    return undefined;
}

/**
 * Replace the browser-tab icon after an upload or reset.
 *
 * The server already renders the correct icon for the initial page load; this
 * helper keeps the tab in sync without a full reload. The version query string
 * makes the new URL distinct so browsers drop a cached icon.
 */
export function applyBrowserFavicon(
    url: string | null | undefined,
    version?: string | number | null,
): void {
    if (typeof document === 'undefined') {
        return;
    }

    const versionQuery =
        version === null || version === undefined || String(version) === ''
            ? ''
            : `v=${encodeURIComponent(String(version))}`;

    // Replace both the server-rendered icon links and any previously managed
    // links. `apple-touch-icon` is intentionally left untouched.
    document
        .querySelectorAll('link[rel~="icon"]')
        .forEach((element) => element.remove());

    if (url) {
        appendIcon(withVersion(url, versionQuery), inferIconType(url));

        return;
    }

    appendIcon(
        withVersion('/asset-files/favicon.ico', versionQuery),
        undefined,
        'any',
    );
    appendIcon(withVersion('/favicon.svg', versionQuery), 'image/svg+xml');
}
