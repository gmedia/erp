import type { ReactNode } from 'react';

/** Pasangan label-nilai kecil untuk item log di drawer. */
export function LogField({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="flex min-w-0 items-baseline justify-between gap-3 py-0.5">
            <span className="shrink-0 text-xs text-muted-foreground">
                {label}
            </span>
            <span className="min-w-0 truncate text-right">{children}</span>
        </div>
    );
}
