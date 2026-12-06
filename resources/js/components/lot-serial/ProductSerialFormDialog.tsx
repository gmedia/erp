'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    productSerialFormSchema,
    type ProductSerialFormData,
} from '@/utils/schemas';
import type { ProductSerial } from './ProductSerialColumns';

interface ProductSerialFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ProductSerial | null;
    onSubmit: (data: ProductSerialFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (entity?: ProductSerial | null): ProductSerialFormData => ({
    warranty_end_date: entity?.warranty_end_date ?? '',
    notes: entity?.notes ?? '',
});

export function ProductSerialFormDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ProductSerialFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ProductSerialFormData, ProductSerial>({
        schema: productSerialFormSchema,
        getDefaults,
        entity,
    });

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('form_fields.product_serials.edit_title')}
            onSubmit={onSubmit}
            isLoading={isLoading}
            className="sm:max-w-[520px]"
        >
            <DatePickerField
                name="warranty_end_date"
                label={{
                    key: 'form_fields.product_serials.warranty_end_date',
                    fallback: 'Warranty Until',
                }}
            />
            <TextareaField
                name="notes"
                label={{
                    key: 'form_fields.product_serials.notes',
                    fallback: 'Notes',
                }}
                placeholder={{
                    key: 'form_fields.product_serials.notes_placeholder',
                    fallback: 'Additional notes (optional)',
                }}
            />
        </EntityForm>
    );
}
