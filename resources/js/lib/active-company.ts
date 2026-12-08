/**
 * Entitas (perusahaan) aktif untuk pengguna multi-perusahaan. Disimpan di sisi klien
 * (localStorage) dan dikirim sebagai header `X-Company-Id` oleh klien API pusat, sehingga
 * tidak ada state per-proses di server (aman untuk Octane).
 */
export const ACTIVE_COMPANY_STORAGE_KEY = 'active_company_id';

/** Event jendela agar komponen (mis. EntitySwitcher) menyelaraskan diri saat entitas aktif berubah. */
export const ACTIVE_COMPANY_CHANGED_EVENT = 'active-company-changed';

export function getActiveCompanyId(): string | null {
    try {
        const value = localStorage.getItem(ACTIVE_COMPANY_STORAGE_KEY);

        return value !== null && /^[1-9]\d*$/.test(value) ? value : null;
    } catch {
        return null;
    }
}

export function setActiveCompanyId(id: number | string | null): void {
    try {
        if (id === null) {
            localStorage.removeItem(ACTIVE_COMPANY_STORAGE_KEY);

            return;
        }

        localStorage.setItem(ACTIVE_COMPANY_STORAGE_KEY, String(id));
    } catch {
        // Penyimpanan tidak tersedia (mode privat): entitas aktif tidak dipersistensi.
    } finally {
        if (typeof window !== 'undefined') {
            window.dispatchEvent(new Event(ACTIVE_COMPANY_CHANGED_EVENT));
        }
    }
}
