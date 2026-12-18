'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { JointOutputsPanel } from '@/components/manufacturing/JointOutputsPanel';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { formatDate } from '@/utils/formatters';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { ProductionOrderCostSummary } from './ProductionOrderCostSummary';
import { ProductionOrderStatusBadge } from './ProductionOrderStatusBadge';
import {
    isEditableOrder,
    trimDecimal,
    type ProductionOrderConfirmAction,
} from './production-order-helpers';

export interface ProductionOrderWorkflowPermissions {
    canEdit: boolean;
    canRelease: boolean;
    canConsume: boolean;
    canComplete: boolean;
    canReverse: boolean;
}

interface ProductionOrderDetailDialogProps {
    open: boolean;
    order: ProductionOrderItem | null;
    /** Pesan galat pemuatan detail (tanpa data basi untuk ditampilkan). */
    error: string | null;
    permissions: ProductionOrderWorkflowPermissions;
    onClose: () => void;
    onConfirm: (
        action: ProductionOrderConfirmAction,
        order: ProductionOrderItem,
    ) => void;
    onIssue: (order: ProductionOrderItem) => void;
    onComplete: (order: ProductionOrderItem) => void;
    onReverse: (order: ProductionOrderItem) => void;
}

const qty = (value: string) => formatNumberByRegionalSettings(value);

function Field({
    labelKey,
    fallback,
    children,
}: Readonly<{
    labelKey: string;
    fallback: string;
    children: React.ReactNode;
}>) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">
                <LabelText label={{ key: labelKey, fallback }} />
            </dt>
            <dd className="truncate text-sm font-medium">{children}</dd>
        </div>
    );
}

function MaterialLines({ order }: Readonly<{ order: ProductionOrderItem }>) {
    return (
        <section className="space-y-2" data-testid="production-order-lines">
            <h3 className="text-sm font-semibold">
                <LabelText
                    label={{
                        key: 'page.production_orders.detail.materials',
                        fallback: 'Raw Materials',
                    }}
                />
            </h3>
            <ul className="divide-y rounded-md border text-sm">
                {order.items.map((line) => (
                    <li
                        key={line.id}
                        className="flex flex-wrap items-start justify-between gap-2 p-2"
                        data-testid="production-order-line"
                    >
                        <div className="min-w-0">
                            <div className="truncate font-medium">
                                {line.product.code} - {line.product.name}
                            </div>
                            {line.product_lot ? (
                                <div className="text-xs text-muted-foreground">
                                    {line.product_lot.lot_number}
                                </div>
                            ) : null}
                        </div>
                        <div className="text-right text-xs tabular-nums">
                            <div>
                                <LabelText
                                    label={{
                                        key: 'page.production_orders.issue.planned',
                                        fallback: 'Planned',
                                    }}
                                />
                                : {qty(line.quantity_planned)}
                            </div>
                            <div>
                                <LabelText
                                    label={{
                                        key: 'page.production_orders.detail.used',
                                        fallback: 'Used',
                                    }}
                                />
                                : {qty(trimDecimal(line.quantity_used))}
                                {line.unit ? ` ${line.unit.name}` : ''}
                            </div>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function WorkflowActions({
    order,
    permissions,
    onConfirm,
    onIssue,
    onComplete,
    onReverse,
}: Readonly<
    Omit<
        ProductionOrderDetailDialogProps,
        'order' | 'onClose' | 'open' | 'error'
    > & {
        order: ProductionOrderItem;
    }
>) {
    const { t } = useTranslation();
    const editable = isEditableOrder(order);
    const cancellable = order.status === 'draft' || order.status === 'released';
    const reversible =
        order.status === 'in_progress' || order.status === 'completed';

    const buttons = [
        permissions.canEdit && editable
            ? {
                  key: 'submit',
                  onClick: () => onConfirm('submit', order),
              }
            : null,
        permissions.canRelease && order.status === 'draft'
            ? {
                  key: 'release',
                  onClick: () => onConfirm('release', order),
              }
            : null,
        permissions.canConsume && order.status === 'released'
            ? { key: 'issue', onClick: () => onIssue(order) }
            : null,
        permissions.canComplete && order.status === 'in_progress'
            ? { key: 'complete', onClick: () => onComplete(order) }
            : null,
        permissions.canReverse && reversible
            ? { key: 'reverse', onClick: () => onReverse(order) }
            : null,
        permissions.canEdit && cancellable
            ? {
                  key: 'cancel',
                  onClick: () => onConfirm('cancel', order),
              }
            : null,
    ].filter((button) => button !== null);

    if (buttons.length === 0) {
        return null;
    }

    return (
        <div
            className="flex flex-wrap gap-2"
            data-testid="production-order-actions"
        >
            {buttons.map((button) => (
                <Button
                    key={button.key}
                    type="button"
                    size="sm"
                    variant={
                        button.key === 'cancel' || button.key === 'reverse'
                            ? 'outline'
                            : 'default'
                    }
                    className="max-sm:h-11"
                    onClick={button.onClick}
                >
                    {t(`page.production_orders.action.${button.key}`)}
                </Button>
            ))}
        </div>
    );
}

function DetailErrorAlert({ error }: Readonly<{ error: string }>) {
    const { t } = useTranslation();

    return (
        <Alert
            variant="destructive"
            role="alert"
            data-testid="production-order-detail-error"
        >
            <AlertDescription>
                {t('page.production_orders.error.detail')} {error}
            </AlertDescription>
        </Alert>
    );
}

/** Detail perintah produksi: alur kerja, bahan baku, biaya & selisih, dan tautan jurnal. */
export function ProductionOrderDetailDialog({
    open,
    order,
    error,
    onClose,
    ...rest
}: Readonly<ProductionOrderDetailDialogProps>) {
    const { t } = useTranslation();

    if (!open) {
        return null;
    }

    if (!order) {
        return (
            <ViewModalShell
                open
                onClose={onClose}
                contentClassName="sm:max-w-3xl"
                title={t('page.production_orders.detail.title')}
                description={t('page.production_orders.detail.description')}
            >
                {error ? (
                    <DetailErrorAlert error={error} />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t('page.production_orders.detail.loading')}
                    </p>
                )}
            </ViewModalShell>
        );
    }

    return (
        <ViewModalShell
            open
            onClose={onClose}
            contentClassName="sm:max-w-3xl"
            title={
                <>
                    {order.order_number} · {order.product.name}
                </>
            }
            description={
                <LabelText
                    label={{
                        key: 'page.production_orders.detail.description',
                        fallback:
                            'Production execution, material issue, output and cost variance.',
                    }}
                />
            }
        >
            <div className="space-y-4" data-testid="production-order-detail">
                {error ? <DetailErrorAlert error={error} /> : null}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <ProductionOrderStatusBadge status={order.status} />
                    <WorkflowActions order={order} {...rest} />
                </div>
                <dl className="grid grid-cols-2 gap-3 md:grid-cols-3">
                    <Field
                        labelKey="page.production_orders.column.quantity"
                        fallback="Quantity"
                    >
                        {qty(order.quantity)}
                        {order.unit ? ` ${order.unit.name}` : ''}
                    </Field>
                    <Field
                        labelKey="page.production_orders.detail.completed"
                        fallback="Completed"
                    >
                        {qty(order.quantity_completed)}
                    </Field>
                    <Field
                        labelKey="page.production_orders.detail.scrapped"
                        fallback="Scrapped"
                    >
                        {qty(order.quantity_scrapped)}
                    </Field>
                    <Field
                        labelKey="page.production_orders.form.source_warehouse"
                        fallback="Source Warehouse"
                    >
                        {order.source_warehouse?.name ?? '-'}
                    </Field>
                    <Field
                        labelKey="page.production_orders.form.target_warehouse"
                        fallback="Target Warehouse"
                    >
                        {order.target_warehouse?.name ?? '-'}
                    </Field>
                    <Field
                        labelKey="page.production_orders.detail.bom"
                        fallback="BOM"
                    >
                        {order.bom_version
                            ? `${order.bom_version.bom.code} · v${order.bom_version.version_number}`
                            : '-'}
                    </Field>
                    <Field
                        labelKey="page.production_orders.column.planned_start"
                        fallback="Planned Start"
                    >
                        {order.planned_start_date
                            ? formatDate(order.planned_start_date)
                            : '-'}
                    </Field>
                    <Field
                        labelKey="page.production_orders.detail.actual_start"
                        fallback="Actual Start"
                    >
                        {order.actual_start_date
                            ? formatDate(order.actual_start_date)
                            : '-'}
                    </Field>
                    <Field
                        labelKey="page.production_orders.detail.actual_end"
                        fallback="Actual End"
                    >
                        {order.actual_end_date
                            ? formatDate(order.actual_end_date)
                            : '-'}
                    </Field>
                </dl>
                <MaterialLines order={order} />
                <ProductionOrderCostSummary order={order} />
                <JointOutputsPanel mode="production-order" ulid={order.ulid} />
                {order.notes ? (
                    <p className="text-sm whitespace-pre-line text-muted-foreground">
                        {order.notes}
                    </p>
                ) : null}
            </div>
        </ViewModalShell>
    );
}
