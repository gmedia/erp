'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { productLotFormSchema, type ProductLotFormData } from '@/utils/schemas';
import type { ProductLot } from './ProductLotColumns';

interface ProductLotFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ProductLot | null;
    onSubmit: (data: ProductLotFormData) => void;
    isLoading?: boolean;
}

const IMMUTABLE_LOT_FIELDS: readonly string[] = [
    'product_id',
    'warehouse_id',
    'lot_number',
];

const STATUS_EDITABLE_LOT_STATUSES: readonly string[] = [
    'active',
    'quarantine',
];

const toLotStatus = (
    status: string | undefined,
): ProductLotFormData['status'] => {
    switch (status) {
        case 'quarantine':
        case 'expired':
        case 'depleted':
            return status;
        default:
            return 'active';
    }
};

const isStatusEditable = (entity?: ProductLot | null): boolean =>
    !entity || STATUS_EDITABLE_LOT_STATUSES.includes(entity.status);

const getDefaults = (entity?: ProductLot | null): ProductLotFormData => ({
    product_id: entity?.product ? String(entity.product.id) : '',
    warehouse_id: entity?.warehouse ? String(entity.warehouse.id) : '',
    lot_number: entity?.lot_number ?? '',
    manufacture_date: entity?.manufacture_date ?? '',
    expiry_date: entity?.expiry_date ?? '',
    status: toLotStatus(entity?.status),
    notes: entity?.notes ?? '',
});

export function ProductLotFormDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ProductLotFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ProductLotFormData, ProductLot>({
        schema: productLotFormSchema,
        getDefaults,
        entity,
    });
    const titleKey = entity
        ? 'form_fields.product_lots.edit_title'
        : 'form_fields.product_lots.add_title';

    const handleSubmit = (data: ProductLotFormData) => {
        if (!entity) {
            onSubmit(data);

            return;
        }
        const lockedFields = isStatusEditable(entity)
            ? IMMUTABLE_LOT_FIELDS
            : [...IMMUTABLE_LOT_FIELDS, 'status'];

        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(
                    ([key]) => !lockedFields.includes(key),
                ),
            ) as ProductLotFormData,
        );
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(titleKey)}
            onSubmit={handleSubmit}
            isLoading={isLoading}
            className="sm:max-w-[600px]"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <AsyncSelectField
                    name="product_id"
                    disabled={Boolean(entity)}
                    label={{
                        key: 'form_fields.product_lots.product',
                        fallback: 'Product',
                    }}
                    url="/api/products"
                    initialLabel={entity?.product?.name ?? undefined}
                    placeholder={{
                        key: 'form_fields.product_lots.product_placeholder',
                        fallback: 'Select product',
                    }}
                />
                <AsyncSelectField
                    name="warehouse_id"
                    disabled={Boolean(entity)}
                    label={{
                        key: 'form_fields.product_lots.warehouse',
                        fallback: 'Warehouse',
                    }}
                    url="/api/warehouses"
                    initialLabel={entity?.warehouse?.name ?? undefined}
                    placeholder={{
                        key: 'form_fields.product_lots.warehouse_placeholder',
                        fallback: 'Select warehouse',
                    }}
                />
            </div>
            <InputField
                name="lot_number"
                disabled={Boolean(entity)}
                label={{
                    key: 'form_fields.product_lots.lot_number',
                    fallback: 'Lot Number',
                }}
                placeholder={{
                    key: 'form_fields.product_lots.lot_number_placeholder',
                    fallback: 'e.g. LOT-2026-0001',
                }}
            />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <DatePickerField
                    name="manufacture_date"
                    label={{
                        key: 'form_fields.product_lots.manufacture_date',
                        fallback: 'Manufacture Date',
                    }}
                />
                <DatePickerField
                    name="expiry_date"
                    label={{
                        key: 'form_fields.product_lots.expiry_date',
                        fallback: 'Expiry Date',
                    }}
                />
            </div>
            {isStatusEditable(entity) && (
                <SelectField
                    name="status"
                    label={{
                        key: 'form_fields.product_lots.status',
                        fallback: 'Status',
                    }}
                    options={[
                        {
                            value: 'active',
                            label: {
                                key: 'page.product_lots.status_active',
                                fallback: 'Active',
                            },
                        },
                        {
                            value: 'quarantine',
                            label: {
                                key: 'page.product_lots.status_quarantine',
                                fallback: 'Quarantine',
                            },
                        },
                    ]}
                />
            )}
            <TextareaField
                name="notes"
                label={{
                    key: 'form_fields.product_lots.notes',
                    fallback: 'Notes',
                }}
                placeholder={{
                    key: 'form_fields.product_lots.notes_placeholder',
                    fallback: 'Additional notes (optional)',
                }}
            />
        </EntityForm>
    );
}
