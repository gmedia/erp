import type { PortalAccount } from '@/types/portal';

/**
 * Penyimpanan sesi portal eksternal (T5B-PR3, #1294).
 *
 * Kunci **wajib berbeda** dari sesi staf internal (`api_token` di `lib/token-storage.ts`):
 * token portal tidak boleh terbaca oleh instance axios internal, dan sebaliknya. Portal juga
 * tidak memakai `active_company_id` internal karena perusahaan dikunci oleh token portal.
 */
export const PORTAL_TOKEN_STORAGE_KEY = 'portal_api_token';

export const PORTAL_ACCOUNT_STORAGE_KEY = 'portal_account';

export const PORTAL_SESSION_EXPIRED_EVENT = 'portal-session-expired';

function storage(): Storage | null {
    if (globalThis.window === undefined) {
        return null;
    }

    try {
        return globalThis.localStorage;
    } catch {
        return null;
    }
}

export function getPortalToken(): string | null {
    return storage()?.getItem(PORTAL_TOKEN_STORAGE_KEY) ?? null;
}

export function setPortalToken(token: string, account: PortalAccount): void {
    const target = storage();
    if (target === null) {
        return;
    }

    target.setItem(PORTAL_TOKEN_STORAGE_KEY, token);
    target.setItem(PORTAL_ACCOUNT_STORAGE_KEY, JSON.stringify(account));
}

export function getCachedPortalAccount(): PortalAccount | null {
    const raw = storage()?.getItem(PORTAL_ACCOUNT_STORAGE_KEY);
    if (!raw) {
        return null;
    }

    try {
        return JSON.parse(raw) as PortalAccount;
    } catch {
        return null;
    }
}

export function cachePortalAccount(account: PortalAccount): void {
    storage()?.setItem(PORTAL_ACCOUNT_STORAGE_KEY, JSON.stringify(account));
}

export function clearPortalSession(): void {
    const target = storage();
    target?.removeItem(PORTAL_TOKEN_STORAGE_KEY);
    target?.removeItem(PORTAL_ACCOUNT_STORAGE_KEY);
}
