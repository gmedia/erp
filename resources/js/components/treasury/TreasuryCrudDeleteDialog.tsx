'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';

interface TreasuryCrudDeleteDialogProps<T extends object> {
    itemToDelete: T | null;
    handleDeleteConfirm: () => void;
    handleDeleteCancel: () => void;
    isDeleting: boolean;
    getDeleteMessage: (item: T) => string;
}

export function TreasuryCrudDeleteDialog<T extends object>({
    itemToDelete,
    handleDeleteConfirm,
    handleDeleteCancel,
    isDeleting,
    getDeleteMessage,
}: Readonly<TreasuryCrudDeleteDialogProps<T>>) {
    return (
        <DeleteConfirmationDialog
            open={!!itemToDelete}
            onOpenChange={(open) => !open && handleDeleteCancel()}
            item={itemToDelete}
            onConfirm={handleDeleteConfirm}
            isLoading={isDeleting}
            getDeleteMessage={getDeleteMessage}
        />
    );
}
