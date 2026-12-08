'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { todayIso } from '@/utils/treasury-helpers';
import { memo } from 'react';
import { trimDecimal } from './production-order-helpers';
import {
    productionOrderCompleteSchema,
    type ProductionOrderCompleteFormData,
} from './production-order-schemas';
import { usePostOrderAction } from './usePostOrderAction';

interface ProductionOrderCompleteDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    order: ProductionOrderItem;
}

function getDefaults(
    order?: ProductionOrderItem | null,
): ProductionOrderCompleteFormData {
    return {
        completion_date: todayIso(),
        quantity_completed: order ? trimDecimal(order.quantity) : '',
        quantity_scrapped: '',
        overhead_cost: '',
        lot_number: '',
        expiry_date: '',
        serial_numbers: '',
    };
}

function buildPayload(
    values: ProductionOrderCompleteFormData,
    tracking: string,
) {
    const serials = values.serial_numbers
        .split('\n')
        .map((serial) => serial.trim())
        .filter((serial) => serial !== '');
    const inbound =
        tracking === 'none'
            ? null
            : {
                  ...(values.lot_number
                      ? { lot_number: values.lot_number.trim() }
                      : {}),
                  ...(values.expiry_date
                      ? { expiry_date: values.expiry_date }
                      : {}),
                  ...(tracking === 'serial' ? { serial_numbers: serials } : {}),
              };

    return {
        completion_date: values.completion_date,
        quantity_completed: values.quantity_completed,
        ...(values.quantity_scrapped
            ? { quantity_scrapped: values.quantity_scrapped }
            : {}),
        ...(values.overhead_cost
            ? { overhead_cost: values.overhead_cost }
            : {}),
        ...(inbound ? { inbound_lot: inbound } : {}),
    };
}

function CompleteInner({
    open,
    onOpenChange,
    order,
}: Readonly<ProductionOrderCompleteDialogProps>) {
    const { t } = useTranslation();
    const tracking = order.product.tracking_mode ?? 'none';
    const form = useEntityForm<
        ProductionOrderCompleteFormData,
        ProductionOrderItem
    >({
        schema: productionOrderCompleteSchema,
        getDefaults,
        entity: order,
    });
    const { saving, apiError, submit } = usePostOrderAction(
        order,
        'complete',
        form,
        () => onOpenChange(false),
    );

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.production_orders.complete.title')}
            submitLabel={t('page.production_orders.action.complete')}
            isLoading={saving}
            className="sm:max-w-[640px]"
            onSubmit={(values) => submit(buildPayload(values, tracking))}
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="production-order-complete-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}
            <p className="text-sm text-muted-foreground">
                {t('page.production_orders.complete.description', {
                    number: order.order_number,
                })}
            </p>
            <DatePickerField
                name="completion_date"
                label={{
                    key: 'page.production_orders.complete.date',
                    fallback: 'Completion Date',
                }}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <InputField
                    name="quantity_completed"
                    inputMode="decimal"
                    label={{
                        key: 'page.production_orders.complete.quantity_completed',
                        fallback: 'Quantity Completed',
                    }}
                />
                <InputField
                    name="quantity_scrapped"
                    inputMode="decimal"
                    label={{
                        key: 'page.production_orders.complete.quantity_scrapped',
                        fallback: 'Quantity Scrapped',
                    }}
                />
            </div>
            <InputField
                name="overhead_cost"
                inputMode="decimal"
                label={{
                    key: 'page.production_orders.complete.overhead_cost',
                    fallback: 'Actual Overhead Cost',
                }}
            />
            <p className="-mt-2 text-xs text-muted-foreground">
                {t('page.production_orders.complete.overhead_hint')}
            </p>
            {tracking === 'none' ? null : (
                <div className="grid gap-3 sm:grid-cols-2">
                    <InputField
                        name="lot_number"
                        label={{
                            key: 'page.production_orders.complete.lot_number',
                            fallback: 'Finished Goods Lot Number',
                        }}
                    />
                    <DatePickerField
                        name="expiry_date"
                        label={{
                            key: 'page.production_orders.complete.expiry_date',
                            fallback: 'Expiry Date',
                        }}
                    />
                    {tracking === 'serial' ? (
                        <TextareaField
                            name="serial_numbers"
                            className="sm:col-span-2"
                            label={{
                                key: 'page.production_orders.complete.serial_numbers',
                                fallback: 'Serial Numbers (one per line)',
                            }}
                        />
                    ) : null}
                </div>
            )}
        </EntityForm>
    );
}

/** Dialog catat output & scrap (selesaikan produksi); dipasang ulang tiap dibuka. */
export const ProductionOrderCompleteDialog =
    memo<ProductionOrderCompleteDialogProps>(
        function ProductionOrderCompleteDialog(props) {
            return (
                <CompleteInner
                    key={props.open ? `complete-${props.order.ulid}` : 'closed'}
                    {...props}
                />
            );
        },
    );
