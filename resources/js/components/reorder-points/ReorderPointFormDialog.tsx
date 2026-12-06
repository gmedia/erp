'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    reorderPointFormSchema,
    type ReorderPointFormData,
} from '@/utils/schemas';
import { type WarehouseReorderPoint } from './ReorderPointColumns';

interface ReorderPointFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: WarehouseReorderPoint | null;
    onSubmit: (data: ReorderPointFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (
    entity?: WarehouseReorderPoint | null,
): ReorderPointFormData => ({
    warehouse_id: entity ? String(entity.warehouse_id) : '',
    product_id: entity ? String(entity.product_id) : '',
    preferred_supplier_id: entity?.preferred_supplier_id
        ? String(entity.preferred_supplier_id)
        : '',
    min_qty: entity?.min_qty ?? '0',
    max_qty: entity?.max_qty ?? '',
    reorder_qty: entity?.reorder_qty ?? '1',
    lead_time_days: entity ? String(entity.lead_time_days) : '7',
    is_active: entity?.is_active ?? true,
    notes: entity?.notes ?? '',
});

export function ReorderPointFormDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ReorderPointFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ReorderPointFormData, WarehouseReorderPoint>({
        schema: reorderPointFormSchema,
        getDefaults,
        entity,
    });
    const titleKey = entity
        ? 'form_fields.reorder_points.edit_title'
        : 'form_fields.reorder_points.add_title';
    const title = t(titleKey);

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                title === titleKey
                    ? entity
                        ? 'Edit Reorder Point'
                        : 'Add Reorder Point'
                    : title
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
            className="sm:max-w-[600px]"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <AsyncSelectField
                    name="warehouse_id"
                    disabled={Boolean(entity)}
                    label={{
                        key: 'form_fields.reorder_points.warehouse',
                        fallback: 'Warehouse',
                    }}
                    url="/api/warehouses"
                    initialLabel={entity?.warehouse?.name ?? undefined}
                    placeholder={{
                        key: 'form_fields.reorder_points.warehouse_placeholder',
                        fallback: 'Select warehouse',
                    }}
                />
                <AsyncSelectField
                    name="product_id"
                    disabled={Boolean(entity)}
                    label={{
                        key: 'form_fields.reorder_points.product',
                        fallback: 'Product',
                    }}
                    url="/api/products"
                    initialLabel={entity?.product?.name ?? undefined}
                    placeholder={{
                        key: 'form_fields.reorder_points.product_placeholder',
                        fallback: 'Select product',
                    }}
                />
            </div>
            <AsyncSelectField
                name="preferred_supplier_id"
                label={{
                    key: 'form_fields.reorder_points.preferred_supplier',
                    fallback: 'Preferred Supplier (optional)',
                }}
                url="/api/suppliers"
                initialLabel={entity?.preferred_supplier?.name ?? undefined}
                placeholder={{
                    key: 'form_fields.reorder_points.preferred_supplier_placeholder',
                    fallback: 'Select supplier',
                }}
            />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <InputField
                    name="min_qty"
                    type="number"
                    min={0}
                    step="0.0001"
                    label={{
                        key: 'form_fields.reorder_points.min_qty',
                        fallback: 'Min Qty',
                    }}
                />
                <InputField
                    name="max_qty"
                    type="number"
                    min={0}
                    step="0.0001"
                    label={{
                        key: 'form_fields.reorder_points.max_qty',
                        fallback: 'Max Qty (optional)',
                    }}
                />
                <InputField
                    name="reorder_qty"
                    type="number"
                    min={0}
                    step="0.0001"
                    label={{
                        key: 'form_fields.reorder_points.reorder_qty',
                        fallback: 'Reorder Qty',
                    }}
                />
            </div>
            <InputField
                name="lead_time_days"
                type="number"
                min={0}
                max={365}
                step={1}
                label={{
                    key: 'form_fields.reorder_points.lead_time_days',
                    fallback: 'Lead Time (days)',
                }}
            />
            <SwitchField
                name="is_active"
                label={{
                    key: 'form_fields.reorder_points.is_active',
                    fallback: 'Active',
                }}
            />
            <TextareaField
                name="notes"
                label={{
                    key: 'form_fields.reorder_points.notes',
                    fallback: 'Notes',
                }}
                placeholder={{
                    key: 'form_fields.reorder_points.notes_placeholder',
                    fallback: 'Additional notes (optional)',
                }}
            />
        </EntityForm>
    );
}
