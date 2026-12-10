import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import type { LabelTranslator } from '@/components/common/report-format-helpers';
import { EntityDetailTabs } from '@/components/pipeline/EntityDetailTabs';
import { EntityStateActions } from '@/components/pipeline/EntityStateActions';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import React from 'react';

import {
    PurchaseRequest,
    type PurchaseRequestItem,
} from '@/types/purchase-request';

interface PurchaseRequestViewModalProps {
    open: boolean;
    onClose: () => void;
    item: PurchaseRequest | null;
}

const formatAmount = (value: string | number | null | undefined): string =>
    formatCurrencyByRegionalSettings(value ?? 0, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });

const formatQuantity = (value: string | number | null | undefined): string =>
    formatNumberByRegionalSettings(value ?? 0, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });

function createPurchaseRequestItemColumns(
    translate: LabelTranslator,
): ViewModalItemsTableColumn<PurchaseRequestItem>[] {
    return [
        {
            key: 'product',
            header: translate('column.product', 'Product'),
            render: (item) => item.product?.name || '-',
        },
        {
            key: 'unit',
            header: translate('column.unit', 'Unit'),
            render: (item) => item.unit?.name || '-',
        },
        {
            key: 'quantity',
            header: translate('column.quantity', 'Quantity'),
            align: 'right',
            render: (item) => formatQuantity(item.quantity),
        },
        {
            key: 'estimated_unit_price',
            header: translate('column.estimated_unit_price', 'Est. Unit Price'),
            align: 'right',
            render: (item) => formatAmount(item.estimated_unit_price),
        },
        {
            key: 'estimated_total',
            header: translate('column.estimated_total', 'Est. Total'),
            align: 'right',
            render: (item) => formatAmount(item.estimated_total),
        },
    ];
}

export const PurchaseRequestViewModal = React.memo(
    ({ item, open, onClose }: PurchaseRequestViewModalProps) => {
        const [timelineKey, setTimelineKey] = React.useState(() => Date.now());
        const queryClient = useQueryClient();
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) =>
            translateOr(t, key, fallback);

        if (!item) return null;

        const itemColumns = createPurchaseRequestItemColumns(tr);
        const priorityLabel = item.priority
            ? tr(
                  `form_fields.purchase_requests.priority_${item.priority}`,
                  item.priority,
              )
            : '-';

        const handleStateChange = () => {
            setTimelineKey(Date.now());
            void queryClient.invalidateQueries({
                queryKey: ['purchase-requests'],
            });
        };

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.purchase_requests.view_title',
                    'Purchase Request Details',
                )}
                description={tr(
                    'page.purchase_requests.view_description',
                    'View details and requested items',
                )}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
                footer={
                    <EntityStateActions
                        entityType="purchase_request"
                        entityId={item.ulid}
                        onStateChange={handleStateChange}
                    />
                }
            >
                <EntityDetailTabs
                    entityType="purchase_request"
                    entityId={item.ulid}
                    timelineKey={timelineKey}
                >
                    <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                        <div className="space-y-6 py-2">
                            <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                                <ViewField
                                    label={tr('column.pr_number', 'PR Number')}
                                    value={item.pr_number}
                                />
                                <ViewField
                                    label={tr('column.branch', 'Branch')}
                                    value={item.branch?.name}
                                />
                                <ViewField
                                    label={tr(
                                        'column.department',
                                        'Department',
                                    )}
                                    value={item.department?.name}
                                />
                                <ViewField
                                    label={tr(
                                        'column.requested_by',
                                        'Requested By',
                                    )}
                                    value={item.requester?.name}
                                />
                                <ViewField
                                    label={tr(
                                        'column.request_date',
                                        'Request Date',
                                    )}
                                    value={formatDateByRegionalSettings(
                                        item.request_date,
                                    )}
                                />
                                <ViewField
                                    label={tr(
                                        'column.required_date',
                                        'Required Date',
                                    )}
                                    value={formatDateByRegionalSettings(
                                        item.required_date,
                                    )}
                                />
                                <ViewField
                                    label={tr('column.priority', 'Priority')}
                                    value={<Badge>{priorityLabel}</Badge>}
                                />
                                <ViewField
                                    label={tr('column.status', 'Status')}
                                    value={
                                        <StatusBadgeLabel
                                            status={item.status}
                                        />
                                    }
                                />
                                <ViewField
                                    label={tr(
                                        'column.estimated_amount',
                                        'Estimated Amount',
                                    )}
                                    value={formatAmount(item.estimated_amount)}
                                />
                                <ViewField
                                    label={tr('column.notes', 'Notes')}
                                    value={item.notes || '-'}
                                />
                            </div>

                            <ViewModalItemsTable
                                items={item.items}
                                columns={itemColumns}
                                minWidthClassName="min-w-[720px]"
                                title={tr('column.items', 'Items')}
                                getRowKey={(row) => row.id}
                            />
                        </div>
                    </div>
                </EntityDetailTabs>
            </ViewModalShell>
        );
    },
);
