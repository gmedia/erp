'use client';

import type { ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';

interface ViewModalShellProps {
    open: boolean;
    onClose: () => void;
    title: ReactNode;
    description: ReactNode;
    children: ReactNode;
    contentClassName?: string;
    headerClassName?: string;
    footerClassName?: string;
    footer?: ReactNode;
    hideFooter?: boolean;
}

export function ViewModalShell({
    open,
    onClose,
    title,
    description,
    children,
    contentClassName,
    headerClassName,
    footerClassName,
    footer,
    hideFooter = false,
}: Readonly<ViewModalShellProps>) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent
                mobileFullscreen
                className={cn(
                    'flex max-h-dvh flex-col gap-3 overflow-hidden p-4 sm:max-h-[90vh] sm:max-w-lg',
                    'max-sm:pb-[calc(var(--safe-area-bottom)+1rem)]',
                    contentClassName,
                )}
                closeLabel={t('common.close')}
                // Di ponsel footer menyediakan satu tombol Tutup; tombol X
                // bawaan disembunyikan agar tidak ada dua tombol tutup.
                closeButtonClassName={hideFooter ? undefined : 'max-sm:hidden'}
            >
                <DialogHeader
                    className={cn(
                        'shrink-0 gap-1 pr-8 max-sm:pr-14',
                        headerClassName,
                    )}
                >
                    <DialogTitle className="text-base leading-tight">
                        {title}
                    </DialogTitle>
                    <DialogDescription className="text-xs">
                        {description}
                    </DialogDescription>
                </DialogHeader>

                <div
                    data-slot="view-modal-scroll"
                    className="min-h-0 flex-1 overflow-y-auto"
                >
                    {children}
                </div>

                {!hideFooter && (
                    <DialogFooter
                        className={cn(
                            'shrink-0 gap-2',
                            'max-sm:[&_a]:min-h-11 max-sm:[&_button]:min-h-11',
                            footer &&
                                'max-sm:flex-row max-sm:flex-wrap max-sm:items-center max-sm:justify-between max-sm:border-t max-sm:bg-background max-sm:pt-3',
                            footerClassName,
                        )}
                    >
                        {footer}
                        <Button
                            type="button"
                            variant={footer ? 'outline' : 'default'}
                            onClick={onClose}
                            className={cn(
                                'max-sm:h-11 max-sm:min-h-11',
                                footer && 'max-sm:ml-auto max-sm:shrink-0',
                            )}
                        >
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                )}
            </DialogContent>
        </Dialog>
    );
}
