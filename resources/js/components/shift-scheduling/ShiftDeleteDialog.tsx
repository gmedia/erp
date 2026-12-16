'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';

type ShiftDeleteTarget = {
    title: string;
    description: string;
};

export function ShiftDeleteDialog({
    deleting,
    onClose,
    onConfirm,
}: Readonly<{
    deleting: ShiftDeleteTarget | null;
    onClose: () => void;
    onConfirm: () => void;
}>) {
    return (
        <DeleteConfirmationDialog<ShiftDeleteTarget>
            open={deleting !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            item={deleting}
            title={deleting?.title}
            getDeleteMessage={(target) => target.description}
            onConfirm={onConfirm}
        />
    );
}
