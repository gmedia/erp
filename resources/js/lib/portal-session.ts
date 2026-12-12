import type { PortalAccount } from '@/types/portal';

/**
 * Sesi portal eksternal (T5B-PR5, #1296).
 *
 * Token portal sengaja terpisah dari `api_token` staf internal: akun portal bukan `User`
 * dan tokennya hanya boleh dipakai ke `/api/portal/v1/*`. Dengan pemisahan ini membuka
 * portal tidak menimpa sesi staf dan sebaliknya.
 */

const TOKEN_KEY = 'portal_api_token';
const ACCOUNT_KEY = 'portal_account';

export const PORTAL_SESSION_EXPIRED_EVENT = 'portal-session-expired';

function getStorage(): Storage | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

export function getPortalToken(): string | null {
    return getStorage()?.getItem(TOKEN_KEY) ?? null;
}

export function getStoredPortalAccount(): PortalAccount | null {
    const raw = getStorage()?.getItem(ACCOUNT_KEY);

    if (!raw) {
        return null;
    }

    try {
        const parsed = JSON.parse(raw) as PortalAccount;

        return typeof parsed?.id === 'number' &&
            typeof parsed?.ulid === 'string'
            ? parsed
            : null;
    } catch {
        return null;
    }
}

export function setStoredPortalAccount(account: PortalAccount): void {
    getStorage()?.setItem(ACCOUNT_KEY, JSON.stringify(account));
}

export function setPortalSession(token: string, account: PortalAccount): void {
    const storage = getStorage();

    storage?.setItem(TOKEN_KEY, token);
    storage?.setItem(ACCOUNT_KEY, JSON.stringify(account));
}

export function clearPortalSession(): void {
    const storage = getStorage();

    storage?.removeItem(TOKEN_KEY);
    storage?.removeItem(ACCOUNT_KEY);
}
