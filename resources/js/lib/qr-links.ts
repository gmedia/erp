/** Base dan scheme wajib dari server (bukan window.location), agar cetakan tetap valid. */
export function webUrl(base: string | null | undefined, path: string): string {
    const trimmedBase = (base ?? '').replace(/\/+$/, '');

    if (!trimmedBase) {
        return '';
    }

    return `${trimmedBase}${path.startsWith('/') ? path : `/${path}`}`;
}

/** Scheme kosong menghasilkan string kosong agar tidak ada tautan palsu. */
export function deepLink(
    scheme: string | null | undefined,
    path: string,
): string {
    const trimmedScheme = (scheme ?? '').trim();

    if (!trimmedScheme) {
        return '';
    }

    return `${trimmedScheme}://${path.replace(/^\/+/, '')}`;
}
