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
import { useFallbackTranslator } from '@/components/sales/sales-document-shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import axiosInstance from '@/lib/axios';
import {
    type SalesReturn,
    type SalesReturnDeliveryOrderItemOption,
    type SalesReturnDeliveryOrderOption,
    type SalesReturnFormData,
} from '@/types/sales-return';
import { toDateInputValue } from '@/utils/date-format';
import { salesReturnFormSchema } from '@/utils/schemas';

interface SalesReturnFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    salesReturn?: SalesReturn | null;
    item?: SalesReturn | null;
    entity?: SalesReturn | null;
    onSubmit: (data: SalesReturnFormData) => void;
    isLoading?: boolean;
}

const getSalesReturnFormDefaults = (
    salesReturn?: SalesReturn | null,
): SalesReturnFormData => {
    if (!salesReturn) {
        return {
            delivery_order_id: '',
            delivery_order_label: '',
            return_date: toDateInputValue(new Date()),
            reason: '',
            notes: '',
            items: [],
        };
    }

    return {
        delivery_order_id: salesReturn.delivery_order
            ? String(salesReturn.delivery_order.id)
            : '',
        delivery_order_label: salesReturn.delivery_order?.delivery_number ?? '',
        return_date: salesReturn.return_date
            ? toDateInputValue(salesReturn.return_date)
            : toDateInputValue(new Date()),
        reason: salesReturn.reason ?? '',
        notes: salesReturn.notes ?? '',
        items: (salesReturn.items ?? []).map((it) => ({
            delivery_order_item_id: String(it.delivery_order_item_id),
            product_label: it.product?.name ?? '',
            unit_label: it.unit?.name ?? '',
            returnable_quantity: it.quantity,
            quantity: Number(it.quantity || 0),
            unit_price: Number(it.unit_price || 0),
            notes: it.notes ?? '',
        })),
    };
};

export const SalesReturnFormDialog = memo<SalesReturnFormDialogProps>(
    function SalesReturnFormDialog({
        open,
        onOpenChange,
        salesReturn,
        item,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const translate = useFallbackTranslator();
        const fl = (key: string, fallback: string) =>
            translate(`form_fields.sales_returns.${key}`, fallback);

        const active = salesReturn || item || entity;
        const defaultValues = useMemo(
            () => getSalesReturnFormDefaults(active),
            [active],
        );

        const form = useForm<SalesReturnFormData>({
            resolver: zodResolver(salesReturnFormSchema) as Resolver<
                SalesReturnFormData,
                unknown,
                SalesReturnFormData
            >,
            defaultValues,
        });

        const { fields, replace, remove } = useFieldArray({
            control: form.control,
            name: 'items',
        });

        // ULID surat jalan (route key, Rule 10) untuk memuat baris; `delivery_order_id` tetap numerik.
        const [selectedDeliveryUlid, setSelectedDeliveryUlid] = useState<
            string | null
        >(null);

        // Reset state setiap dialog dibuka agar Add tidak membawa nilai sesi sebelumnya.
        useEffect(() => {
            if (!open) return;
            setSelectedDeliveryUlid(null);
            form.reset(defaultValues);
            // eslint-disable-next-line react-hooks/exhaustive-deps
        }, [open]);

        useEffect(() => {
            if (!selectedDeliveryUlid || active) {
                return;
            }

            let cancelled = false;

            axiosInstance
                .get(
                    `/api/sales-returns/delivery-order-options/${selectedDeliveryUlid}/items`,
                )
                .then((response) => {
                    if (cancelled) return;
                    const rows: SalesReturnDeliveryOrderItemOption[] =
                        response.data?.data ?? [];
                    replace(
                        rows
                            .filter(
                                (row) => Number(row.returnable_quantity) > 0,
                            )
                            .map((row) => ({
                                delivery_order_item_id: String(row.id),
                                product_label: row.product?.name ?? '',
                                unit_label: row.unit?.name ?? '',
                                returnable_quantity: row.returnable_quantity,
                                quantity: Number(row.returnable_quantity),
                                unit_price: Number(row.unit_price || 0),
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
        }, [selectedDeliveryUlid, active, replace]);

        useResetFormOnDefaultValues(form, defaultValues);

        const handleFormSubmit = (data: SalesReturnFormData) => {
            onSubmit(data);
        };

        const handleDeliveryOrderSelect = (
            order: SalesReturnDeliveryOrderOption,
        ) => {
            setSelectedDeliveryUlid(order.ulid);
            if (!form.getValues('reason')) {
                form.setValue(
                    'reason',
                    fl('default_reason', 'Customer return'),
                    {
                        shouldValidate: false,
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
                        ? fl('edit_title', 'Edit Sales Return')
                        : fl('add_title', 'Add Sales Return')
                }
                onSubmit={handleFormSubmit}
                isLoading={isLoading}
                className="sm:max-w-[960px]"
            >
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AsyncSelectField<SalesReturnDeliveryOrderOption>
                        name="delivery_order_id"
                        label={fl('delivery_order', 'Delivery Order')}
                        placeholder={fl(
                            'delivery_order_placeholder',
                            'Select Delivery Order',
                        )}
                        url="/api/sales-returns/delivery-order-options"
                        initialLabel={active?.delivery_order?.delivery_number}
                        onItemSelect={handleDeliveryOrderSelect}
                        disabled={Boolean(active)}
                    />
                    <DatePickerField
                        name="return_date"
                        label={fl('return_date', 'Return Date')}
                    />
                    <InputField name="reason" label={fl('reason', 'Reason')} />
                </div>
                <TextareaField name="notes" label={fl('notes', 'Notes')} />

                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {fl('items_title', 'Returned Items')}
                    </p>
                    {fields.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {fl(
                                'items_empty',
                                'Select a delivery order to load its returnable items.',
                            )}
                        </p>
                    ) : (
                        <ul className="divide-y rounded-md border">
                            {fields.map((field, index) => (
                                <li
                                    key={field.id}
                                    className="grid grid-cols-1 gap-2 p-3 sm:grid-cols-[1fr_auto_auto_auto]"
                                >
                                    <div>
                                        <p className="text-sm font-medium">
                                            {field.product_label || '-'}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {fl('returnable', 'Returnable')}:{' '}
                                            {field.returnable_quantity}{' '}
                                            {field.unit_label}
                                        </p>
                                    </div>
                                    {/* register (bukan update()) agar fokus & desimal "1." tidak terputus. */}
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        aria-label={fl(
                                            'quantity',
                                            'Return Qty',
                                        )}
                                        {...form.register(
                                            `items.${index}.quantity`,
                                            { valueAsNumber: true },
                                        )}
                                        className="w-full sm:w-32"
                                    />
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        aria-label={fl(
                                            'unit_price',
                                            'Unit Price',
                                        )}
                                        {...form.register(
                                            `items.${index}.unit_price`,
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
