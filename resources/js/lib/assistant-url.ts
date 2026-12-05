/**
 * Sanitasi URL untuk jawaban Asisten AI (§6.2.3).
 *
 * Hanya path internal SPA yang diizinkan (mis. `/vehicle-loans?status=x#y`).
 * Skema eksternal, protocol-relative `//`, backslash, spasi, dan karakter
 * kontrol ditolak agar tautan dari model tidak pernah membawa pengguna keluar
 * dari aplikasi atau menjalankan skrip.
 */
// eslint-disable-next-line no-useless-escape
export const ASSISTANT_SAFE_URL_REGEX = /^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/;

function hasControlCharacter(value: string): boolean {
    for (let i = 0; i < value.length; i++) {
        const code = value.charCodeAt(i);
        if (code <= 0x1f || code === 0x7f) {
            return true;
        }
    }

    return false;
}

export function sanitizeAssistantUrl(rawUrl: string): string | null {
    const url = rawUrl.trim();

    if (url === '' || hasControlCharacter(url)) {
        return null;
    }

    if (url.includes('\\') || /\s/.test(url) || url.includes('//')) {
        return null;
    }

    if (/^[a-zA-Z][a-zA-Z0-9+.-]*:/.test(url)) {
        return null;
    }

    return ASSISTANT_SAFE_URL_REGEX.test(url) ? url : null;
}

/**
 * Dipakai sebagai `urlTransform` react-markdown: URL yang tidak lulus
 * sanitasi menjadi string kosong sehingga href berbahaya tidak pernah keluar.
 */
export function assistantMarkdownUrlTransform(url: string): string {
    return sanitizeAssistantUrl(url) ?? '';
}
