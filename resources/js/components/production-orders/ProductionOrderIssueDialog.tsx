'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type {
    ProductLotOption,
    ProductionOrderItem,
} from '@/types/manufacturing-production-order';
import { todayIso } from '@/utils/treasury-helpers';
import { memo } from 'react';
import { useFieldArray, useFormContext } from 'react-hook-form';
import { trimDecimal, warehouseOfLine } from './production-order-helpers';
import {
    productionOrderIssueSchema,
    type ProductionOrderIssueFormData,
} from './production-order-schemas';
import { usePostOrderAction } from './usePostOrderAction';

interface ProductionOrderIssueDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    order: ProductionOrderItem;
}

function getDefaults(
    order?: ProductionOrderItem | null,
): ProductionOrderIssueFormData {
    return {
        issue_date: todayIso(),
        items: (order?.items ?? []).map((line) => ({
            id: line.id,
            quantity_used: trimDecimal(line.quantity_planned),
            product_lot_id: line.product_lot_id
                ? String(line.product_lot_id)
                : '',
        })),
    };
}

const lotLabel = (lot: ProductLotOption) =>
    `${lot.lot_number} (${trimDecimal(lot.available_quantity)})`;

const isLotTracked = (order: ProductionOrderItem, lineId: number) =>
    order.items.find((item) => item.id === lineId)?.product.tracking_mode ===
    'lot';

/** Baris bahan baku: kuantitas yang dikeluarkan dan, untuk produk ber-lot, pemilih lot WMS. */
function IssueLines({ order }: Readonly<{ order: ProductionOrderItem }>) {
    const { t } = useTranslation();
    const { control } = useFormContext<ProductionOrderIssueFormData>();
    // `keyName` khusus agar `id` baris (id numerik item order) tidak ditimpa id internal useFieldArray.
    const { fields } = useFieldArray({
        control,
        name: 'items',
        keyName: 'fieldKey',
    });

    return (
        <section
            className="space-y-2"
            data-testid="production-order-issue-lines"
        >
            {fields.map((field, index) => {
                const line = order.items.find((item) => item.id === field.id);
                if (!line) {
                    return null;
                }
                const warehouseId = warehouseOfLine(order, line);
                // Hanya lot aktif di cabang/gudang order: lot karantina/kedaluwarsa pasti ditolak backend (422).
                const lotUrl =
                    `/api/product-lots?product_id=${line.product_id}&available_only=1&status=active` +
                    (order.branch_id ? `&branch_id=${order.branch_id}` : '') +
                    (warehouseId ? `&warehouse_id=${warehouseId}` : '');

                return (
                    <div
                        key={field.fieldKey}
                        data-testid="production-order-issue-row"
                        className="grid grid-cols-2 gap-3 rounded-md border p-3 md:grid-cols-6"
                    >
                        <div className="col-span-2 md:col-span-6">
                            <div className="font-medium">
                                {line.product.code} - {line.product.name}
                            </div>
                            <div className="text-xs text-muted-foreground">
                                {t('page.production_orders.issue.planned')}:{' '}
                                {trimDecimal(line.quantity_planned)}
                                {line.unit ? ` ${line.unit.name}` : ''}
                            </div>
                        </div>
                        <InputField
                            name={`items.${index}.quantity_used`}
                            inputMode="decimal"
                            className="md:col-span-2"
                            label={{
                                key: 'page.production_orders.issue.quantity',
                                fallback: 'Quantity to issue',
                            }}
                        />
                        {line.product.tracking_mode === 'lot' ? (
                            <AsyncSelectField<ProductLotOption>
                                name={`items.${index}.product_lot_id`}
                                url={lotUrl}
                                labelFn={lotLabel}
                                initialLabel={line.product_lot?.lot_number}
                                className="col-span-2 md:col-span-4"
                                label={{
                                    key: 'page.production_orders.issue.lot',
                                    fallback: 'Lot',
                                }}
                                placeholder={{
                                    key: 'page.production_orders.issue.select_lot',
                                    fallback: 'Automatic (FIFO / FEFO)',
                                }}
                                leadingOption={{
                                    value: '',
                                    label: t(
                                        'page.production_orders.issue.select_lot',
                                    ),
                                }}
                            />
                        ) : null}
                    </div>
                );
            })}
        </section>
    );
}

function IssueInner({
    open,
    onOpenChange,
    order,
}: Readonly<ProductionOrderIssueDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<
        ProductionOrderIssueFormData,
        ProductionOrderItem
    >({
        schema: productionOrderIssueSchema,
        getDefaults,
        entity: order,
    });
    const { saving, apiError, submit } = usePostOrderAction(
        order,
        'issue',
        form,
        () => onOpenChange(false),
    );

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.production_orders.issue.title')}
            submitLabel={t('page.production_orders.action.issue')}
            isLoading={saving}
            className="sm:max-w-[760px]"
            onSubmit={(values) =>
                submit({
                    issue_date: values.issue_date,
                    items: values.items.map((line) => ({
                        id: line.id,
                        quantity_used: line.quantity_used,
                        // Baris ber-lot selalu mengirim kunci (null = kembali ke otomatis FIFO/FEFO);
                        // backend memakai array_key_exists sehingga null menghapus lot yang sudah ditetapkan.
                        ...(isLotTracked(order, line.id)
                            ? {
                                  product_lot_id: line.product_lot_id
                                      ? Number(line.product_lot_id)
                                      : null,
                              }
                            : {}),
                    })),
                })
            }
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="production-order-issue-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}
            <p className="text-sm text-muted-foreground">
                {t('page.production_orders.issue.description', {
                    number: order.order_number,
                })}
            </p>
            <DatePickerField
                name="issue_date"
                label={{
                    key: 'page.production_orders.issue.date',
                    fallback: 'Issue Date',
                }}
            />
            <IssueLines order={order} />
        </EntityForm>
    );
}

/** Dialog keluarkan bahan baku (konsumsi): kuantitas dan lot WMS per baris; dipasang ulang tiap dibuka. */
export const ProductionOrderIssueDialog = memo<ProductionOrderIssueDialogProps>(
    function ProductionOrderIssueDialog(props) {
        return (
            <IssueInner
                key={props.open ? `issue-${props.order.ulid}` : 'closed'}
                {...props}
            />
        );
    },
);
