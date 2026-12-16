'use client';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { useTranslation } from '@/contexts/i18n-context';

export function ShiftDeleteDialog({
    deleting,
    onClose,
    onConfirm,
}: Readonly<{
    deleting: { title: string; description: string } | null;
    onClose: () => void;
    onConfirm: () => void;
}>) {
    const { t } = useTranslation();

    return (
        <AlertDialog
            open={deleting !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{deleting?.title ?? ''}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {deleting?.description ?? ''}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>
                        {t('shift_scheduling.common.cancel')}
                    </AlertDialogCancel>
                    <AlertDialogAction onClick={onConfirm}>
                        {t('shift_scheduling.common.delete')}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
