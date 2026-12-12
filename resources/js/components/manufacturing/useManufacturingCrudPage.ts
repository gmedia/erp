'use client';

import { useManufacturingCrudMutations } from '@/components/manufacturing/useManufacturingCrudMutations';
import {
    useManufacturingList,
    type ManufacturingListTable,
} from '@/components/manufacturing/useManufacturingList';
import { useCallback, useState } from 'react';

export function useManufacturingCrudPage<T extends { ulid: string }>({
    resource,
    queryKey,
    table,
    filters,
    savedMessage,
    deletedMessage,
}: Readonly<{
    resource: string;
    queryKey: string[];
    table: ManufacturingListTable;
    filters?: Record<string, string>;
    savedMessage: string;
    deletedMessage: string;
}>) {
    const query = useManufacturingList<T>({ resource, table, filters });
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<T | null>(null);
    const [deleting, setDeleting] = useState<T | null>(null);

    const openCreate = useCallback(() => {
        setEditing(null);
        setDialogOpen(true);
    }, []);

    const openEdit = useCallback((record: T) => {
        setEditing(record);
        setDialogOpen(true);
    }, []);

    const closeDialog = useCallback(() => {
        setDialogOpen(false);
        setEditing(null);
    }, []);

    const { saveMutation, deleteMutation } = useManufacturingCrudMutations<T>({
        resource,
        queryKey,
        editing,
        savedMessage,
        deletedMessage,
        onSaved: closeDialog,
        onDeleted: () => setDeleting(null),
    });

    return {
        query,
        table,
        dialogOpen,
        editing,
        deleting,
        setDeleting,
        openCreate,
        openEdit,
        closeDialog,
        saveMutation,
        deleteMutation,
    };
}
