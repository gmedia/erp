'use client';

import EntityForm from '@/components/common/EntityForm';
import { type ReactNode } from 'react';
import { type FieldValues, type UseFormReturn } from 'react-hook-form';

interface TaxEntityFormShellProps<TFormData extends FieldValues> {
    form: UseFormReturn<TFormData, unknown, TFormData>;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    onSubmit: (data: TFormData) => void;
    isLoading?: boolean;
    children: ReactNode;
}

export function TaxEntityFormShell<TFormData extends FieldValues>({
    form,
    open,
    onOpenChange,
    title,
    onSubmit,
    isLoading = false,
    children,
}: Readonly<TaxEntityFormShellProps<TFormData>>) {
    return (
        <EntityForm<TFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            {children}
        </EntityForm>
    );
}
