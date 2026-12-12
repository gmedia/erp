'use client';

import { ManufacturingDeleteDialog } from '@/components/manufacturing/ManufacturingDeleteDialog';
import type { ReactNode } from 'react';

type ManufacturingCrudDialogsState<T extends { ulid: string }> = {
    dialogOpen: boolean;
    editing: T | null;
    deleting: T | null;
    setDeleting: (item: T | null) => void;
    closeDialog: () => void;
    saveMutation: {
        isPending: boolean;
        mutate: (payload: Record<string, unknown>) => void;
    };
    deleteMutation: {
        isPending: boolean;
        mutate: (item: T) => void;
    };
};

export function ManufacturingCrudDialogs<
    T extends { ulid: string; code: string },
>({
    crud,
    deleteTitle,
    deleteDescription,
    renderForm,
}: Readonly<{
    crud: ManufacturingCrudDialogsState<T>;
    deleteTitle: string;
    deleteDescription: (record: T) => string;
    renderForm: (props: {
        record: T | null;
        isSaving: boolean;
        onClose: () => void;
        onSubmit: (payload: Record<string, unknown>) => void;
    }) => ReactNode;
}>) {
    const { dialogOpen, editing, deleting, setDeleting, closeDialog } = crud;

    return (
        <>
            {dialogOpen
                ? renderForm({
                      record: editing,
                      isSaving: crud.saveMutation.isPending,
                      onClose: closeDialog,
                      onSubmit: (payload) => crud.saveMutation.mutate(payload),
                  })
                : null}

            <ManufacturingDeleteDialog
                open={deleting !== null}
                title={deleteTitle}
                description={
                    deleting !== null ? deleteDescription(deleting) : ''
                }
                isDeleting={crud.deleteMutation.isPending}
                onClose={() => setDeleting(null)}
                onConfirm={() => {
                    if (deleting !== null) {
                        crud.deleteMutation.mutate(deleting);
                    }
                }}
            />
        </>
    );
}
