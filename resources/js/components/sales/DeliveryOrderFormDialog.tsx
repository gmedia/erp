'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo } from 'react';
import { type Resolver, useFieldArray, useForm } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import axiosInstance from '@/lib/axios';
import {
    type DeliveryOrder,
    type DeliveryOrderFormData,
    type DeliveryOrderSalesOrderItemOption,
} from '@/types/delivery-order';
import { toDateInputValue } from '@/utils/date-format';
import { deliveryOrderFormSchema } from '@/utils/schemas';

interface DeliveryOrderFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    deliveryOrder?: DeliveryOrder | null;
    item?: DeliveryOrder | null;
    entity?: DeliveryOrder | null;
    onSubmit: (data: DeliveryOrderFormData) => void;
    isLoading?: boolean;
}

const getDeliveryOrderFormDefaults = (
    deliveryOrder?: DeliveryOrder | null,
): DeliveryOrderFormData => {
    if (!deliveryOrder) {
        return {
            sales_order_id: '',
            sales_order_label: '',
            warehouse_id: '',
            warehouse_label: '',
            delivery_date: toDateInputValue(new Date()),
            shipping_address: '',
            driver_name: '',
            vehicle_number: '',
            tracking_number: '',
            notes: '',
            items: [],
        };
    }

    return {
        sales_order_id: deliveryOrder.sales_order
            ? String(deliveryOrder.sales_order.id)
            : '',
        sales_order_label: deliveryOrder.sales_order?.order_number ?? '',
        warehouse_id: deliveryOrder.warehouse
            ? String(deliveryOrder.warehouse.id)
            : '',
        warehouse_label: deliveryOrder.warehouse?.name ?? '',
        delivery_date: deliveryOrder.delivery_date
            ? toDateInputValue(deliveryOrder.delivery_date)
            : toDateInputValue(new Date()),
        shipping_address: deliveryOrder.shipping_address ?? '',
        driver_name: deliveryOrder.driver_name ?? '',
        vehicle_number: deliveryOrder.vehicle_number ?? '',
        tracking_number: deliveryOrder.tracking_number ?? '',
        notes: deliveryOrder.notes ?? '',
        items: (deliveryOrder.items ?? []).map((it) => ({
            sales_order_item_id: String(it.sales_order_item_id),
            product_label: it.product?.name ?? '',
            remaining_quantity: it.quantity_ordered,
            quantity_delivered: Number(it.quantity_delivered || 0),
            notes: it.notes ?? '',
        })),
    };
};

export const DeliveryOrderFormDialog = memo<DeliveryOrderFormDialogProps>(
    function DeliveryOrderFormDialog({
        open,
        onOpenChange,
        deliveryOrder,
        item,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const { t } = useTranslation();
        const fl = (key: string, fallback: string) => {
            const translated = t(`form_fields.delivery_orders.${key}`);
            return translated === `form_fields.delivery_orders.${key}`
                ? fallback
                : translated;
        };

        const active = deliveryOrder || item || entity;
        const defaultValues = useMemo(
            () => getDeliveryOrderFormDefaults(active),
            [active],
        );

        const form = useForm<DeliveryOrderFormData>({
            resolver: zodResolver(deliveryOrderFormSchema) as Resolver<
                DeliveryOrderFormData,
                unknown,
                DeliveryOrderFormData
            >,
            defaultValues,
        });

        const { fields, replace, update } = useFieldArray({
            control: form.control,
            name: 'items',
        });

        const salesOrderId = form.watch('sales_order_id');

        useEffect(() => {
            if (!salesOrderId || active) {
                return;
            }

            let cancelled = false;

            axiosInstance
                .get(
                    `/api/delivery-orders/sales-order-options/${salesOrderId}/items`,
                )
                .then((response) => {
                    if (cancelled) return;
                    const rows: DeliveryOrderSalesOrderItemOption[] =
                        response.data?.data ?? [];
                    replace(
                        rows
                            .filter((row) => Number(row.remaining_quantity) > 0)
                            .map((row) => ({
                                sales_order_item_id: String(row.id),
                                product_label: row.product?.name ?? '',
                                remaining_quantity: row.remaining_quantity,
                                quantity_delivered: Number(
                                    row.remaining_quantity,
                                ),
                                notes: '',
                            })),
                    );
                })
                .catch(() => {
                    if (!cancelled) replace([]);
                });

            return () => {
                cancelled = true;
            };
        }, [salesOrderId, active, replace]);

        useResetFormOnDefaultValues(form, defaultValues);

        const handleFormSubmit = (data: DeliveryOrderFormData) => {
            onSubmit(data);
        };

        return (
            <EntityForm
                form={form}
                open={open}
                onOpenChange={onOpenChange}
                title={
                    active
                        ? fl('edit_title', 'Edit Delivery Order')
                        : fl('add_title', 'Add Delivery Order')
                }
                onSubmit={handleFormSubmit}
                isLoading={isLoading}
                className="sm:max-w-[960px]"
            >
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AsyncSelectField
                        name="sales_order_id"
                        label={fl('sales_order', 'Sales Order')}
                        placeholder={fl(
                            'sales_order_placeholder',
                            'Select Sales Order',
                        )}
                        url="/api/delivery-orders/sales-order-options"
                        initialLabel={active?.sales_order?.order_number}
                    />
                    <AsyncSelectField
                        name="warehouse_id"
                        label={fl('warehouse', 'Warehouse')}
                        placeholder={fl(
                            'warehouse_placeholder',
                            'Select Warehouse',
                        )}
                        url="/api/warehouses"
                        initialLabel={active?.warehouse?.name}
                    />
                    <DatePickerField
                        name="delivery_date"
                        label={fl('delivery_date', 'Delivery Date')}
                    />
                    <InputField
                        name="driver_name"
                        label={fl('driver_name', 'Driver')}
                    />
                    <InputField
                        name="vehicle_number"
                        label={fl('vehicle_number', 'Vehicle Number')}
                    />
                    <InputField
                        name="tracking_number"
                        label={fl('tracking_number', 'Tracking Number')}
                    />
                </div>
                <TextareaField
                    name="shipping_address"
                    label={fl('shipping_address', 'Shipping Address')}
                />
                <TextareaField name="notes" label={fl('notes', 'Notes')} />

                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {fl('items_title', 'Delivery Items')}
                    </p>
                    {fields.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {fl(
                                'items_empty',
                                'Select a sales order to load its stockable items.',
                            )}
                        </p>
                    ) : (
                        <ul className="divide-y rounded-md border">
                            {fields.map((field, index) => (
                                <li
                                    key={field.id}
                                    className="grid grid-cols-1 gap-2 p-3 sm:grid-cols-[1fr_auto]"
                                >
                                    <div>
                                        <p className="text-sm font-medium">
                                            {field.product_label || '-'}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {fl('remaining', 'Remaining')}:{' '}
                                            {field.remaining_quantity}
                                        </p>
                                    </div>
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        aria-label={fl(
                                            'quantity_delivered',
                                            'Delivered Qty',
                                        )}
                                        value={field.quantity_delivered}
                                        onChange={(event) =>
                                            update(index, {
                                                ...field,
                                                quantity_delivered: Number(
                                                    event.target.value,
                                                ),
                                            })
                                        }
                                        className="w-full sm:w-32"
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </EntityForm>
        );
    },
);
