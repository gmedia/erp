'use client';

import { usePortalAuth } from '@/contexts/portal-auth-context';
import { LoaderCircle } from 'lucide-react';
import { useEffect } from 'react';
import { Navigate } from 'react-router-dom';

type PortalType = 'customer' | 'supplier';

/**
 * Guard rute portal eksternal: token portal saja, tidak memakai sesi staf internal.
 * Akun dengan `portal_type` berbeda tidak boleh masuk ke area portal tipe lain.
 */
export function PortalRoute({
    children,
    portalType = 'customer',
}: Readonly<{
    children: React.ReactNode;
    portalType?: PortalType;
}>) {
    const { account, isLoading, logout } = usePortalAuth();
    const typeMismatch = account !== null && account.portal_type !== portalType;

    useEffect(() => {
        if (typeMismatch) {
            void logout();
        }
    }, [logout, typeMismatch]);

    if (isLoading) {
        return (
            <div className="flex min-h-svh w-full items-center justify-center bg-background">
                <LoaderCircle className="size-8 animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (account === null) {
        return <Navigate to="/portal/login" replace />;
    }

    if (typeMismatch) {
        return (
            <Navigate
                to="/portal/login"
                replace
                state={{ portalNotice: 'portal_ui.login.customer_only' }}
            />
        );
    }

    return <>{children}</>;
}
