const LOOPBACK_HOSTNAMES = new Set(['localhost', '127.0.0.1', '[::1]']);

/**
 * `true` bila base URL web QR hanya bisa dibuka di server itu sendiri, sehingga
 * QR cetak tidak berfungsi ketika dipindai dari ponsel lain.
 */
export function isLoopbackHttpUrl(base: string | null | undefined): boolean {
    const value = (base ?? '').trim();

    if (!/^https?:\/\//i.test(value)) {
        return false;
    }

    try {
        return LOOPBACK_HOSTNAMES.has(new URL(value).hostname);
    } catch {
        return false;
    }
}
