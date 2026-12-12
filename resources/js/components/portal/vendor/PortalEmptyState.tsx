import { Inbox } from 'lucide-react';

interface PortalEmptyStateProps {
    title: string;
    description?: string;
}

export function PortalEmptyState({
    title,
    description,
}: Readonly<PortalEmptyStateProps>) {
    return (
        <div className="flex flex-col items-center justify-center gap-2 rounded-xl bg-card px-6 py-10 text-center">
            <Inbox
                className="size-8 text-muted-foreground"
                aria-hidden="true"
            />
            <p className="text-sm font-semibold">{title}</p>
            {description ? (
                <p className="max-w-md text-xs text-muted-foreground">
                    {description}
                </p>
            ) : null}
        </div>
    );
}
