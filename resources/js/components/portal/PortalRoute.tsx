'use client';

import { usePortalAuth } from '@/contexts/portal-auth-context';
import { LoaderCircle } from 'lucide-react';
import { Navigate } from 'react-router-dom';

/** Guard rute portal eksternal: token portal saja, tidak memakai sesi staf internal. */
export function PortalRoute({
    children,
}: Readonly<{ children: React.ReactNode }>) {
    const { account, isLoading } = usePortalAuth();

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

    return <>{children}</>;
}
