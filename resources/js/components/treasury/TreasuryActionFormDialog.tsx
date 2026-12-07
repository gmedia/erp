'use client';

import { type ReactNode } from 'react';
import {
    type DefaultValues,
    type FieldValues,
    type Resolver,
    useForm,
} from 'react-hook-form';
import { type ZodType } from 'zod';

import EntityForm from '@/components/common/EntityForm';
import { zodResolver } from '@hookform/resolvers/zod';

interface TreasuryActionFormDialogProps<TValues extends FieldValues> {
    title: string;
    submitLabel: string;
    schema: ZodType;
    defaults: TValues;
    isLoading: boolean;
    onSubmit: (values: TValues) => void;
    onCancel: () => void;
    children: ReactNode;
}

/**
 * Dialog masukan untuk aksi workflow Treasury (pencairan, pengembalian sisa, pembayaran).
 * Dipasang hanya saat aktif, sehingga nilai awal selalu segar pada setiap pembukaan.
 */
export function TreasuryActionFormDialog<TValues extends FieldValues>({
    title,
    submitLabel,
    schema,
    defaults,
    isLoading,
    onSubmit,
    onCancel,
    children,
}: Readonly<TreasuryActionFormDialogProps<TValues>>) {
    const form = useForm<TValues>({
        resolver: zodResolver(schema as never) as Resolver<TValues>,
        defaultValues: defaults as DefaultValues<TValues>,
    });

    return (
        <EntityForm<TValues>
            form={form}
            open
            onOpenChange={(open) => !open && onCancel()}
            title={title}
            submitLabel={submitLabel}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            {children}
        </EntityForm>
    );
}
