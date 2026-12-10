'use client';

import portalAxios from '@/lib/portal-axios';
import {
    cachePortalAccount,
    clearPortalSession,
    getCachedPortalAccount,
    getPortalToken,
    PORTAL_SESSION_EXPIRED_EVENT,
    setPortalToken,
} from '@/lib/portal-token-storage';
import type { PortalAccount, PortalLoginResponse } from '@/types/portal';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
} from 'react';

interface PortalAuthContextValue {
    account: PortalAccount | null;
    isLoading: boolean;
    login: (
        companyCode: string,
        email: string,
        password: string,
    ) => Promise<PortalAccount>;
    logout: () => Promise<void>;
    refresh: () => Promise<void>;
}

const PortalAuthContext = createContext<PortalAuthContextValue | null>(null);

/**
 * Sesi portal eksternal terisolasi (T5B-PR3, #1294).
 *
 * Provider ini hanya membungkus rute `/portal/*`; token staf internal tidak pernah dibaca dan
 * token portal tidak pernah dipakai oleh instance axios internal.
 */
export function PortalAuthProvider({
    children,
}: Readonly<{ children: React.ReactNode }>) {
    const [account, setAccount] = useState<PortalAccount | null>(() =>
        getPortalToken() === null ? null : getCachedPortalAccount(),
    );
    const [isLoading, setIsLoading] = useState<boolean>(
        () => getPortalToken() !== null,
    );

    const refresh = useCallback(async (): Promise<void> => {
        if (getPortalToken() === null) {
            setAccount(null);
            setIsLoading(false);

            return;
        }

        try {
            const response = await portalAxios.get('/api/portal/v1/auth/me');
            const next = (response.data?.data ??
                response.data) as PortalAccount;

            cachePortalAccount(next);
            setAccount(next);
        } catch {
            clearPortalSession();
            setAccount(null);
        } finally {
            setIsLoading(false);
        }
    }, []);

    useEffect(() => {
        void refresh();
    }, [refresh]);

    useEffect(() => {
        const handleExpired = (): void => {
            clearPortalSession();
            setAccount(null);
            setIsLoading(false);
        };

        globalThis.window?.addEventListener(
            PORTAL_SESSION_EXPIRED_EVENT,
            handleExpired,
        );

        return () => {
            globalThis.window?.removeEventListener(
                PORTAL_SESSION_EXPIRED_EVENT,
                handleExpired,
            );
        };
    }, []);

    const login = useCallback(
        async (
            companyCode: string,
            email: string,
            password: string,
        ): Promise<PortalAccount> => {
            const response = await portalAxios.post<PortalLoginResponse>(
                '/api/portal/v1/auth/login',
                {
                    company_code: companyCode,
                    email,
                    password,
                },
            );
            const payload = response.data;

            setPortalToken(payload.access_token, payload.account);
            setAccount(payload.account);
            setIsLoading(false);

            return payload.account;
        },
        [],
    );

    const logout = useCallback(async (): Promise<void> => {
        try {
            if (getPortalToken() !== null) {
                await portalAxios.post('/api/portal/v1/auth/logout');
            }
        } catch {
            // Token mungkin sudah kedaluwarsa; sesi lokal tetap dibersihkan.
        } finally {
            clearPortalSession();
            setAccount(null);
        }
    }, []);

    const value = useMemo<PortalAuthContextValue>(
        () => ({ account, isLoading, login, logout, refresh }),
        [account, isLoading, login, logout, refresh],
    );

    return (
        <PortalAuthContext.Provider value={value}>
            {children}
        </PortalAuthContext.Provider>
    );
}

export function usePortalAuth(): PortalAuthContextValue {
    const context = useContext(PortalAuthContext);

    if (context === null) {
        throw new Error(
            'usePortalAuth must be used within a PortalAuthProvider',
        );
    }

    return context;
}
