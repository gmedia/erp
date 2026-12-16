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

type ShiftFormDialogProps = Readonly<{
    title: string;
    description: string;
    onClose: () => void;
    onSave: () => void;
    isSaving: boolean;
    canSave?: boolean;
    contentClassName?: string;
    children: ReactNode;
}>;

export function ShiftFormDialog({
    title,
    description,
    onClose,
    onSave,
    isSaving,
    canSave = true,
    contentClassName,
    children,
}: ShiftFormDialogProps) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className={contentClassName}>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                {children}

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('shift_scheduling.common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={onSave}
                        disabled={isSaving || !canSave}
                    >
                        {t('shift_scheduling.common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
