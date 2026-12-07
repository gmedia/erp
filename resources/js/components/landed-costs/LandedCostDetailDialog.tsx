'use client';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    LANDED_COST_API,
    LANDED_COST_QUERY_KEY,
    formatLandedCostAmount,
    formatLandedCostQuantity,
} from '@/components/landed-costs/landed-cost-helpers';
import {
    buildLandedCostStatusActions,
    type LandedCostStatusAction,
} from '@/components/landed-costs/landedCostStatusActions';
import { useLandedCostStatusAction } from '@/components/landed-costs/useLandedCostStatusAction';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import {
    type LandedCost,
    type LandedCostAllocation,
    type LandedCostLine,
} from '@/types/landed-cost';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { translateOr } from '@/utils/i18nFallback';
import { useQuery } from '@tanstack/react-query';
import { memo, useState } from 'react';

export interface LandedCostDetailDialogProps {
    open: boolean;
    onClose: () => void;
    item: LandedCost | null;
}

export const LandedCostDetailDialog = memo<LandedCostDetailDialogProps>(
    function LandedCostDetailDialog({ open, onClose, item }) {
        const { t } = useTranslation();
        const { can } = usePermissions();
        const tr = (key: string, fallback: string) =>
            translateOr(t, `form_fields.landed_costs.${key}`, fallback);
        const trPage = (key: string, fallback: string) =>
            translateOr(t, `page.landed_costs.${key}`, fallback);

        const ulid = item?.ulid;
        const detailQuery = useQuery({
            queryKey: [...LANDED_COST_QUERY_KEY, 'detail', ulid],
            enabled: open && Boolean(ulid),
            queryFn: async () => {
                const response = await axiosInstance.get<{
                    data: LandedCost;
                }>(`${LANDED_COST_API}/${ulid}`);
                return response.data.data;
            },
        });

        const { run, processing } = useLandedCostStatusAction({
            onPosted: onClose,
        });
        const [pending, setPending] = useState<LandedCostStatusAction | null>(
            null,
        );

        if (!item) return null;

        const detail: LandedCost = detailQuery.data ?? item;
        const statusActions = buildLandedCostStatusActions(
            detail,
            can('landed_cost.post'),
            trPage,
        );
        const pendingConfig = statusActions.find(
            ({ action }) => action === pending,
        );
        const showAllocations =
            detail.status === 'posted' || (detail.allocations?.length ?? 0) > 0;

        const lineColumns: ViewModalItemsTableColumn<LandedCostLine>[] = [
            {
                key: 'cost_type',
                header: trPage('col_cost_type', 'Cost Type'),
                render: (line) =>
                    trPage(`cost_type_${line.cost_type}`, line.cost_type),
            },
            {
                key: 'description',
                header: trPage('col_description', 'Description'),
                render: (line) => line.description,
            },
            {
                key: 'amount',
                header: trPage('col_amount', 'Amount'),
                align: 'right',
                render: (line) =>
                    formatLandedCostAmount(line.amount, detail.currency),
            },
            {
                key: 'base_amount',
                header: trPage('col_base_amount', 'Amount (IDR)'),
                align: 'right',
                render: (line) => formatLandedCostAmount(line.base_amount),
            },
        ];

        const allocationColumns: ViewModalItemsTableColumn<LandedCostAllocation>[] =
            [
                {
                    key: 'original_qty',
                    header: trPage('col_original_qty', 'Original Qty'),
                    align: 'right',
                    render: (a) => formatLandedCostQuantity(a.original_qty),
                },
                {
                    key: 'remaining_qty_at_post',
                    header: trPage(
                        'col_remaining_qty',
                        'Remaining Qty at Posting',
                    ),
                    align: 'right',
                    render: (a) =>
                        formatLandedCostQuantity(a.remaining_qty_at_post),
                },
                {
                    key: 'allocated_amount',
                    header: trPage('col_allocated_amount', 'Allocated Amount'),
                    align: 'right',
                    render: (a) => formatLandedCostAmount(a.allocated_amount),
                },
                {
                    key: 'inventory_amount',
                    header: trPage('col_inventory_amount', 'To Inventory'),
                    align: 'right',
                    render: (a) => formatLandedCostAmount(a.inventory_amount),
                },
                {
                    key: 'cogs_amount',
                    header: trPage('col_cogs_amount', 'To COGS'),
                    align: 'right',
                    render: (a) => formatLandedCostAmount(a.cogs_amount),
                },
                {
                    key: 'unit_cost_delta',
                    header: trPage('col_unit_cost_delta', 'Unit Cost Change'),
                    align: 'right',
                    render: (a) => formatLandedCostAmount(a.unit_cost_delta),
                },
            ];

        const handleStatusConfirm = async () => {
            if (pending && (await run(detail, pending))) setPending(null);
        };

        return (
            <>
                <ViewModalShell
                    open={open}
                    onClose={onClose}
                    title={trPage('detail_title', 'Landed Cost Details')}
                    description={detail.landed_cost_number}
                    contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-5xl"
                    footer={statusActions.map(({ action, label }) => (
                        <Button
                            key={action}
                            type="button"
                            variant={action === 'post' ? 'default' : 'outline'}
                            disabled={processing}
                            onClick={() => setPending(action)}
                        >
                            {label}
                        </Button>
                    ))}
                >
                    <div className="min-h-0 flex-1 space-y-6 overflow-y-auto py-2 sm:pr-4">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={trPage('number', 'Landed Cost No.')}
                                value={detail.landed_cost_number}
                            />
                            <ViewField
                                label={trPage('goods_receipt', 'Goods Receipt')}
                                value={detail.goods_receipt?.gr_number ?? '-'}
                            />
                            <ViewField
                                label={trPage('cost_date', 'Cost Date')}
                                value={formatDateByRegionalSettings(
                                    detail.cost_date,
                                )}
                            />
                            <ViewField
                                label={trPage(
                                    'allocation_method',
                                    'Allocation Method',
                                )}
                                value={tr(
                                    `method_${detail.allocation_method === 'value' ? 'value' : detail.allocation_method === 'quantity' ? 'quantity' : 'equal'}`,
                                    detail.allocation_method,
                                )}
                            />
                            <ViewField
                                label={trPage('currency', 'Currency')}
                                value={`${detail.currency} (${trPage('fx_rate', 'Exchange Rate')}: ${detail.exchange_rate})`}
                            />
                            <ViewField
                                label={trPage('total_cost', 'Total Cost')}
                                value={formatLandedCostAmount(
                                    detail.total_cost,
                                    detail.currency,
                                )}
                            />
                            <ViewField
                                label={trPage('base_total_cost', 'Total (IDR)')}
                                value={formatLandedCostAmount(
                                    detail.base_total_cost,
                                )}
                            />
                            <ViewField
                                label={trPage('status', 'Status')}
                                value={
                                    <StatusBadgeLabel status={detail.status} />
                                }
                            />
                            <ViewField
                                label={trPage('notes', 'Notes')}
                                value={detail.notes || '-'}
                            />
                        </div>

                        <ViewModalItemsTable<LandedCostLine>
                            title={trPage('section_lines', 'Cost Lines')}
                            items={detail.lines}
                            columns={lineColumns}
                            minWidthClassName="min-w-[560px]"
                            getRowKey={(line) => line.id}
                        />

                        {showAllocations && (
                            <section className="space-y-2">
                                <ViewModalItemsTable<LandedCostAllocation>
                                    title={trPage(
                                        'section_allocations',
                                        'Allocation Breakdown',
                                    )}
                                    items={detail.allocations}
                                    columns={allocationColumns}
                                    minWidthClassName="min-w-[720px]"
                                    getRowKey={(a) => a.id}
                                />
                                {(detail.allocations?.length ?? 0) === 0 && (
                                    <p className="text-sm text-muted-foreground">
                                        {trPage(
                                            'no_allocations',
                                            'No allocations yet. They are created when the landed cost is posted.',
                                        )}
                                    </p>
                                )}
                            </section>
                        )}
                    </div>
                </ViewModalShell>
                <StatusActionDialog
                    config={pendingConfig}
                    processing={processing}
                    processingLabel={translateOr(
                        t,
                        'common.processing',
                        'Processing...',
                    )}
                    onConfirm={() => void handleStatusConfirm()}
                    onCancel={() => setPending(null)}
                />
            </>
        );
    },
);
