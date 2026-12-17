'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

export function FinanceField({
    label,
    htmlFor,
    children,
    className,
}: Readonly<{
    label: string;
    htmlFor?: string;
    children: ReactNode;
    className?: string;
}>) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
        </div>
    );
}

export function FinanceFormDialog({
    title,
    description,
    isSaving,
    canSubmit = true,
    submitLabel,
    onClose,
    onSubmit,
    children,
    size = 'lg',
}: Readonly<{
    title: string;
    description?: string;
    isSaving: boolean;
    canSubmit?: boolean;
    submitLabel?: string;
    onClose: () => void;
    onSubmit: () => void;
    children: ReactNode;
    size?: 'md' | 'lg' | 'xl';
}>) {
    const { t } = useTranslation();
    const widthClass =
        size === 'xl'
            ? 'sm:max-w-5xl'
            : size === 'lg'
              ? 'sm:max-w-2xl'
              : 'sm:max-w-xl';

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className={cn(
                    'max-h-dvh overflow-y-auto sm:max-h-[90vh]',
                    widthClass,
                )}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description ? (
                        <DialogDescription>{description}</DialogDescription>
                    ) : null}
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (canSubmit && !isSaving) {
                            onSubmit();
                        }
                    }}
                >
                    {children}

                    <DialogFooter className="max-sm:flex-row max-sm:justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={isSaving}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!canSubmit || isSaving}>
                            {isSaving
                                ? t('common.saving')
                                : (submitLabel ?? t('common.save'))}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
