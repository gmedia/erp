'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { handleApiError } from '@/utils/errorHandling';
import { Plus } from 'lucide-react';
import { useCallback, useState, type ReactNode } from 'react';

/** Kartu seksi tab proyek: judul + tombol Tambah di kanan, isi di bawah. */
export function ProjectSection({
    title,
    addLabel,
    onAdd,
    children,
    testId,
}: Readonly<{
    title: string;
    addLabel: string;
    onAdd?: () => void;
    children: ReactNode;
    testId: string;
}>) {
    return (
        <Card data-testid={testId} className="gap-3">
            <CardHeader className="flex flex-row items-center justify-between gap-2">
                <CardTitle className="text-base font-semibold">
                    {title}
                </CardTitle>
                {onAdd ? (
                    <Button size="sm" onClick={onAdd}>
                        <Plus className="size-4" aria-hidden="true" />
                        {addLabel}
                    </Button>
                ) : null}
            </CardHeader>
            <CardContent className="min-w-0">{children}</CardContent>
        </Card>
    );
}

export function EmptyRows({ message }: Readonly<{ message: string }>) {
    return (
        <p className="py-8 text-center text-sm text-muted-foreground">
            {message}
        </p>
    );
}

/** Menu aksi baris (Edit/Hapus) yang mengikuti izin; null bila tidak ada aksi. */
export function RowActions<T>({
    item,
    onEdit,
    onDelete,
    extraItems,
}: Readonly<{
    item: T;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    extraItems?: ReactNode[];
}>) {
    if (!onEdit && !onDelete && !extraItems?.length) {
        return null;
    }

    return (
        <GenericActions
            item={item}
            onEdit={onEdit}
            onDelete={onDelete}
            extraItems={extraItems}
        />
    );
}

/** State dialog Tambah/Ubah + konfirmasi hapus untuk satu daftar anak proyek. */
export function useChildDialogs<T>() {
    const [open, setOpen] = useState(false);
    const [entity, setEntity] = useState<T | null>(null);
    const [toDelete, setToDelete] = useState<T | null>(null);

    const openAdd = useCallback(() => {
        setEntity(null);
        setOpen(true);
    }, []);
    const openEdit = useCallback((item: T) => {
        setEntity(item);
        setOpen(true);
    }, []);
    const onOpenChange = useCallback((next: boolean) => {
        setOpen(next);
        if (!next) setEntity(null);
    }, []);

    return {
        open,
        entity,
        toDelete,
        openAdd,
        openEdit,
        onOpenChange,
        askDelete: setToDelete,
        cancelDelete: () => setToDelete(null),
    };
}

/** Konfirmasi hapus anak proyek; galat API (mis. 422 "punya sub-tugas") tampil sebagai toast. */
export function ChildDeleteDialog<T>({
    item,
    title,
    getMessage,
    remove,
    onClose,
}: Readonly<{
    item: T | null;
    title: string;
    getMessage: (item: T) => string;
    remove: (item: T) => Promise<unknown>;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState(false);

    const confirm = async () => {
        if (item === null) return;
        setBusy(true);
        try {
            await remove(item);
            onClose();
        } catch (error: unknown) {
            handleApiError(error, t('page.projects.delete_failed'));
            onClose();
        } finally {
            setBusy(false);
        }
    };

    return (
        <DeleteConfirmationDialog
            open={item !== null}
            onOpenChange={(next) => {
                if (!next) onClose();
            }}
            item={item}
            onConfirm={() => void confirm()}
            isLoading={busy}
            getDeleteMessage={getMessage}
            title={title}
        />
    );
}
