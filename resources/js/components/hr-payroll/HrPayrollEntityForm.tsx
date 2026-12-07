'use client';

import EntityForm from '@/components/common/EntityForm';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type ReactNode } from 'react';
import { type FieldValues } from 'react-hook-form';

interface HrPayrollEntityFormProps<
    TForm extends FieldValues,
    TEntity extends object,
> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TEntity | null;
    onSubmit: (data: TForm) => void;
    isLoading?: boolean;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    schema: any;
    getDefaults: (entity?: TEntity | null) => TForm;
    addTitle: string;
    editTitle: string;
    /** Nama field yang tidak boleh dikirim saat ubah (backend menolaknya pada PUT). */
    lockedOnEdit?: readonly string[];
    children: (isEdit: boolean) => ReactNode;
}

/**
 * Dialog form buat/ubah entitas HR/payroll. `submitLabel` selalu eksplisit
 * ("Tambah"/"Perbarui") dan field terkunci dibuang dari payload ubah.
 */
export function HrPayrollEntityForm<
    TForm extends FieldValues,
    TEntity extends object,
>({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    schema,
    getDefaults,
    addTitle,
    editTitle,
    lockedOnEdit = [],
    children,
}: Readonly<HrPayrollEntityFormProps<TForm, TEntity>>) {
    const { t } = useTranslation();
    const form = useEntityForm<TForm, TEntity>({
        schema,
        getDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;

    const handleSubmit = (data: TForm) => {
        if (!isEdit || lockedOnEdit.length === 0) {
            onSubmit(data);
            return;
        }
        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(
                    ([key]) => !lockedOnEdit.includes(key),
                ),
            ) as unknown as TForm,
        );
    };

    return (
        <EntityForm<TForm>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={isEdit ? editTitle : addTitle}
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            {children(isEdit)}
        </EntityForm>
    );
}
