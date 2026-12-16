'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { useTranslation } from '@/contexts/i18n-context';

type PerformanceDeleteDialogProps<T extends { name: string }> = Readonly<{
    item: T | null;
    isLoading: boolean;
    onClose: () => void;
    onConfirm: (item: T) => void;
}>;

export function PerformanceDeleteDialog<T extends { name: string }>({
    item,
    isLoading,
    onClose,
    onConfirm,
}: PerformanceDeleteDialogProps<T>) {
    const { t } = useTranslation();

    return (
        <DeleteConfirmationDialog<T>
            open={item !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            item={item}
            isLoading={isLoading}
            title={t('performance.ui.delete_title')}
            getDeleteMessage={(target) =>
                t('performance.ui.delete_confirm', { name: target.name })
            }
            onConfirm={() => {
                if (item !== null) {
                    onConfirm(item);
                }
            }}
        />
    );
}
