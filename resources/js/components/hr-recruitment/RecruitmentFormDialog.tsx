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

export function RecruitmentFormDialog({
    title,
    description,
    canSubmit,
    isSaving,
    onClose,
    onSubmit,
    children,
}: Readonly<{
    title: string;
    description: string;
    canSubmit: boolean;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: () => void;
    children: ReactNode;
}>) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">{children}</div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        onClick={onSubmit}
                        disabled={!canSubmit || isSaving}
                    >
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
