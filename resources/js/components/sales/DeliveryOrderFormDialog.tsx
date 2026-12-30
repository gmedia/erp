'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { Trash2 } from 'lucide-react';
import { memo, useEffect, useMemo, useState } from 'react';
import { type Resolver, useFieldArray, useForm } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import axiosInstance from '@/lib/axios';
import {
    type DeliveryOrder,
    type DeliveryOrderFormData,
    type DeliveryOrderSalesOrderItemOption,
    type DeliveryOrderSalesOrderOption,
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
            unit_label: it.unit?.name ?? '',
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

        const { fields, replace, remove } = useFieldArray({
            control: form.control,
            name: 'items',
        });

        // ULID SO (route key, Rule 10) yang dipilih di form; disimpan terpisah dari `sales_order_id` numerik.
        const [selectedOrderUlid, setSelectedOrderUlid] = useState<
            string | null
        >(null);

        // Reset form & state setiap dialog dibuka agar Add tidak membawa nilai/items dari sesi sebelumnya.
        useEffect(() => {
            if (!open) return;
            setSelectedOrderUlid(null);
            form.reset(defaultValues);
            // eslint-disable-next-line react-hooks/exhaustive-deps
        }, [open]);

        useEffect(() => {
            if (!selectedOrderUlid || active) {
                return;
            }

            let cancelled = false;

            axiosInstance
                .get(
                    `/api/delivery-orders/sales-order-options/${selectedOrderUlid}/items`,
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
                                unit_label: row.unit?.name ?? '',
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
        }, [selectedOrderUlid, active, replace]);

        useResetFormOnDefaultValues(form, defaultValues);

        const handleFormSubmit = (data: DeliveryOrderFormData) => {
            onSubmit(data);
        };

        const handleSalesOrderSelect = (
            order: DeliveryOrderSalesOrderOption,
        ) => {
            setSelectedOrderUlid(order.ulid);
            if (!form.getValues('warehouse_id') && order.default_warehouse_id) {
                form.setValue(
                    'warehouse_id',
                    String(order.default_warehouse_id),
                    {
                        shouldValidate: true,
                    },
                );
            }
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
                    <AsyncSelectField<DeliveryOrderSalesOrderOption>
                        name="sales_order_id"
                        label={fl('sales_order', 'Sales Order')}
                        placeholder={fl(
                            'sales_order_placeholder',
                            'Select Sales Order',
                        )}
                        url="/api/delivery-orders/sales-order-options"
                        initialLabel={active?.sales_order?.order_number}
                        onItemSelect={handleSalesOrderSelect}
                        disabled={Boolean(active)}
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
                                    className="grid grid-cols-1 gap-2 p-3 sm:grid-cols-[1fr_auto_auto]"
                                >
                                    <div>
                                        <p className="text-sm font-medium">
                                            {field.product_label || '-'}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {fl('remaining', 'Remaining')}:{' '}
                                            {field.remaining_quantity}{' '}
                                            {field.unit_label}
                                        </p>
                                    </div>
                                    {/* register (bukan update()) agar fokus & desimal "1." tidak terputus. */}
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        aria-label={fl(
                                            'quantity_delivered',
                                            'Delivered Qty',
                                        )}
                                        {...form.register(
                                            `items.${index}.quantity_delivered`,
                                            { valueAsNumber: true },
                                        )}
                                        className="w-full sm:w-32"
                                    />
                                    {fields.length > 1 && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={fl(
                                                'remove_item',
                                                'Remove item',
                                            )}
                                            onClick={() => remove(index)}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </EntityForm>
        );
    },
);
