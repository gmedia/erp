import type { ReactNode } from 'react';

interface PortalDetailFieldProps {
    label: string;
    value: ReactNode;
}

export function PortalDetailField({
    label,
    value,
}: Readonly<PortalDetailFieldProps>) {
    return (
        <div className="min-w-0 space-y-1">
            <p className="text-xs text-muted-foreground">{label}</p>
            <div className="truncate text-sm font-medium">{value}</div>
        </div>
    );
}

export function PortalDetailGrid({
    children,
}: Readonly<{ children: ReactNode }>) {
    return <div className="grid gap-3 sm:grid-cols-2">{children}</div>;
}
