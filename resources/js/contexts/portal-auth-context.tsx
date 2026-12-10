'use client';

import portalApi from '@/lib/portal-api';
import {
    clearPortalSession,
    getPortalToken,
    getStoredPortalAccount,
    PORTAL_SESSION_EXPIRED_EVENT,
    setPortalSession,
    setStoredPortalAccount,
} from '@/lib/portal-session';
import { isVendorPortalAccount } from '@/lib/portal-vendor';
import type { PortalAccount, PortalLoginResponse } from '@/types/portal';
import React, {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useState,
} from 'react';

/**
 * Konteks autentikasi portal eksternal (T5B-PR5, #1296).
 *
 * Sesi disimpan terpisah dari sesi staf internal. Provider hanya menandai
 * `isVendor` untuk akun bertipe `supplier`; akun pelanggan yang mencoba masuk
 * ke portal vendor ditolak sebelum token disimpan.
 */

export class PortalNotVendorError extends Error {
    constructor() {
        super('Portal account is not a vendor account');
        this.name = 'PortalNotVendorError';
    }
}

interface PortalLoginCredentials {
    companyCode: string;
    email: string;
    password: string;
}

interface PortalAuthContextValue {
    account: PortalAccount | null;
    isLoading: boolean;
    isVendor: boolean;
    login: (credentials: PortalLoginCredentials) => Promise<PortalAccount>;
    logout: () => Promise<void>;
    refresh: () => Promise<void>;
}

const PortalAuthContext = createContext<PortalAuthContextValue | null>(null);

export function PortalAuthProvider({
    children,
}: Readonly<{ children: React.ReactNode }>) {
    const [account, setAccount] = useState<PortalAccount | null>(() =>
        getStoredPortalAccount(),
    );
    const [isLoading, setIsLoading] = useState<boolean>(
        () => getPortalToken() !== null,
    );

    const applyAccount = useCallback((next: PortalAccount | null) => {
        setAccount(next);

        if (next) {
            setStoredPortalAccount(next);
        }
    }, []);

    const refresh = useCallback(async () => {
        if (!getPortalToken()) {
            setAccount(null);
            setIsLoading(false);

            return;
        }

        setIsLoading(true);

        try {
            const { data } = await portalApi.get<{ data: PortalAccount }>(
                '/api/portal/v1/auth/me',
            );
            applyAccount(data.data);
        } catch {
            clearPortalSession();
            setAccount(null);
        } finally {
            setIsLoading(false);
        }
    }, [applyAccount]);

    useEffect(() => {
        void refresh();
    }, [refresh]);

    useEffect(() => {
        const handleExpired = () => {
            setAccount(null);
            setIsLoading(false);
        };

        window.addEventListener(PORTAL_SESSION_EXPIRED_EVENT, handleExpired);

        return () => {
            window.removeEventListener(
                PORTAL_SESSION_EXPIRED_EVENT,
                handleExpired,
            );
        };
    }, []);

    const login = useCallback(
        async ({
            companyCode,
            email,
            password,
        }: PortalLoginCredentials): Promise<PortalAccount> => {
            clearPortalSession();

            const { data } = await portalApi.post<PortalLoginResponse>(
                '/api/portal/v1/auth/login',
                {
                    company_code: companyCode.trim(),
                    email: email.trim(),
                    password,
                },
            );

            if (!isVendorPortalAccount(data.account)) {
                // Token tidak disimpan; hapus juga di server agar tidak menjadi token yatim.
                try {
                    await portalApi.post(
                        '/api/portal/v1/auth/logout',
                        undefined,
                        {
                            headers: {
                                Authorization: `Bearer ${data.access_token}`,
                            },
                        },
                    );
                } catch {
                    // Best effort: token tidak pernah dipakai klien.
                }

                throw new PortalNotVendorError();
            }

            setPortalSession(data.access_token, data.account);
            setAccount(data.account);
            setIsLoading(false);

            return data.account;
        },
        [],
    );

    const logout = useCallback(async () => {
        try {
            await portalApi.post('/api/portal/v1/auth/logout');
        } catch {
            // Sesi lokal tetap dibersihkan walau server tidak dapat dihubungi.
        } finally {
            clearPortalSession();
            setAccount(null);
            setIsLoading(false);
        }
    }, []);

    const value = useMemo<PortalAuthContextValue>(
        () => ({
            account,
            isLoading,
            isVendor: isVendorPortalAccount(account),
            login,
            logout,
            refresh,
        }),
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

    if (!context) {
        throw new Error('usePortalAuth must be used within PortalAuthProvider');
    }

    return context;
}
