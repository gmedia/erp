'use client';

import { usePortalAuth } from '@/contexts/portal-auth-context';
import { portalHomePath, type PortalType } from '@/lib/portal/route';
import { LoaderCircle } from 'lucide-react';
import { Navigate } from 'react-router-dom';

/**
 * Guard rute portal eksternal: token portal saja, tidak memakai sesi staf internal.
 * Akun dengan `portal_type` berbeda diarahkan ke portal yang sesuai, bukan ditolak 403.
 */
export function PortalRoute({
    children,
    portalType = 'customer',
}: Readonly<{
    children: React.ReactNode;
    portalType?: PortalType;
}>) {
    const { account, isLoading } = usePortalAuth();
    const typeMismatch = account !== null && account.portal_type !== portalType;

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
        return <Navigate to={portalHomePath(account.portal_type)} replace />;
    }

    return <>{children}</>;
}
