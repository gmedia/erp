'use client';

import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

interface PortalDialogShellProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    footer?: ReactNode;
    children: ReactNode;
    testId: string;
    className?: string;
}

/** Shell dialog portal pelanggan: header + isi scroll + footer aksi. */
export function PortalDialogShell({
    open,
    onClose,
    title,
    description,
    footer,
    children,
    testId,
    className,
}: Readonly<PortalDialogShellProps>) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                mobileFullscreen
                className={cn(
                    'max-h-dvh gap-3 overflow-y-auto p-4 sm:max-w-2xl',
                    className,
                )}
                data-testid={testId}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description ? (
                        <DialogDescription>{description}</DialogDescription>
                    ) : null}
                </DialogHeader>
                {children}
                {footer ? (
                    <DialogFooter className="gap-2 sm:gap-2">
                        {footer}
                    </DialogFooter>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}
