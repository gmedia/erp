'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { todayIso } from '@/utils/treasury-helpers';
import { memo } from 'react';
import {
    productionOrderReverseSchema,
    type ProductionOrderReverseFormData,
} from './production-order-schemas';
import { usePostOrderAction } from './usePostOrderAction';

interface ProductionOrderReverseDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    order: ProductionOrderItem;
}

function getDefaults(): ProductionOrderReverseFormData {
    return { reversal_date: todayIso(), reason: '' };
}

function ReverseInner({
    open,
    onOpenChange,
    order,
}: Readonly<ProductionOrderReverseDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<
        ProductionOrderReverseFormData,
        ProductionOrderItem
    >({
        schema: productionOrderReverseSchema,
        getDefaults,
        entity: order,
    });
    const { saving, apiError, submit } = usePostOrderAction(
        order,
        'reverse',
        form,
        () => onOpenChange(false),
    );

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.production_orders.reverse.title')}
            submitLabel={t('page.production_orders.action.reverse')}
            isLoading={saving}
            className="sm:max-w-[560px]"
            onSubmit={(values) =>
                submit({
                    reversal_date: values.reversal_date,
                    reason: values.reason.trim(),
                })
            }
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="production-order-reverse-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}
            <Alert>
                <AlertDescription>
                    {t('page.production_orders.reverse.description', {
                        number: order.order_number,
                    })}
                </AlertDescription>
            </Alert>
            <DatePickerField
                name="reversal_date"
                label={{
                    key: 'page.production_orders.reverse.date',
                    fallback: 'Reversal Date',
                }}
            />
            <TextareaField
                name="reason"
                label={{
                    key: 'page.production_orders.reverse.reason',
                    fallback: 'Reason',
                }}
            />
        </EntityForm>
    );
}

/** Dialog pembalikan produksi dengan alasan wajib; dipasang ulang tiap dibuka. */
export const ProductionOrderReverseDialog =
    memo<ProductionOrderReverseDialogProps>(
        function ProductionOrderReverseDialog(props) {
            return (
                <ReverseInner
                    key={props.open ? `reverse-${props.order.ulid}` : 'closed'}
                    {...props}
                />
            );
        },
    );
