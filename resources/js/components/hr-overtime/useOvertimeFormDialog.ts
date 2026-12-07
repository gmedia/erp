'use client';

import { useTranslation } from '@/contexts/i18n-context';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient, type QueryKey } from '@tanstack/react-query';
import { useCallback, useEffect, useState } from 'react';

interface UseOvertimeFormDialogOptions<TForm, TEntity> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: TEntity | null;
    form: { reset: (values: TForm) => void };
    getDefaults: (entity?: TEntity | null) => TForm;
    queryKey: QueryKey;
    saveFailedKey: string;
    addTitleKey: string;
    editTitleKey: string;
}

/**
 * Perilaku bersama dialog form lembur: isi ulang saat dibuka, simpan +
 * invalidasi query + tutup, serta props siap-sebar untuk `EntityForm`.
 */
export function useOvertimeFormDialog<TForm, TEntity>({
    open,
    onOpenChange,
    entity,
    form,
    getDefaults,
    queryKey,
    saveFailedKey,
    addTitleKey,
    editTitleKey,
}: Readonly<UseOvertimeFormDialogOptions<TForm, TEntity>>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const isEdit = entity !== null;

    // Isi ulang tiap dialog dibuka: Edit baris yang sama setelah Batal tidak boleh kosong.
    useEffect(() => {
        if (open) {
            form.reset(getDefaults(entity));
        }
    }, [open, entity, form, getDefaults]);

    const save = useCallback(
        async (request: () => Promise<unknown>) => {
            setSaving(true);
            try {
                await request();
                await queryClient.invalidateQueries({ queryKey });
                onOpenChange(false);
            } catch (error: unknown) {
                handleApiError(error, t(saveFailedKey));
            } finally {
                setSaving(false);
            }
        },
        [queryClient, queryKey, onOpenChange, t, saveFailedKey],
    );

    const shellProps = {
        open,
        onOpenChange,
        title: isEdit ? t(editTitleKey) : t(addTitleKey),
        submitLabel: isEdit ? t('common.update') : t('common.add'),
        isLoading: saving,
        className: 'sm:max-w-[640px]',
    };

    return { isEdit, save, shellProps };
}

/** State buka/tutup dialog Tambah/Ubah untuk tab daftar lembur. */
export function useFormDialogState<TEntity>() {
    const [open, setOpen] = useState(false);
    const [entity, setEntity] = useState<TEntity | null>(null);

    const openAdd = useCallback(() => {
        setEntity(null);
        setOpen(true);
    }, []);

    const openEdit = useCallback((item: TEntity) => {
        setEntity(item);
        setOpen(true);
    }, []);

    const onOpenChange = useCallback((next: boolean) => {
        setOpen(next);
        if (!next) setEntity(null);
    }, []);

    return { open, entity, openAdd, openEdit, onOpenChange };
}
