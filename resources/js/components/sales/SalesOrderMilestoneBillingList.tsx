import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type SalesOrder,
    type SalesOrderBillingMilestone,
} from '@/types/sales-order';
import React from 'react';

interface SalesOrderMilestoneBillingListProps {
    readonly salesOrder: SalesOrder;
    readonly formatAmount: (value: string) => string;
    readonly onOrderUpdate?: (order: SalesOrder) => void;
}

type MilestoneAction = 'bill';

interface BillMilestoneResponse {
    sales_order?: SalesOrder;
}

/**
 * Daftar termin milestone dengan aksi tagih. URL memakai `ulid` termin dan SO (Rule 10).
 * Setelah tagih berhasil, SO terbaru dari respons diteruskan ke parent agar status termin dan
 * nominal tertagih langsung berubah tanpa menutup modal.
 */
export const SalesOrderMilestoneBillingList = React.memo(
    ({
        salesOrder,
        formatAmount,
        onOrderUpdate,
    }: SalesOrderMilestoneBillingListProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);

            return translated === key ? fallback : translated;
        };
        const { can } = usePermissions();
        const { run, processing } = useEntityStatusAction<
            SalesOrderBillingMilestone,
            MilestoneAction
        >({
            endpoint: `/api/sales-orders/${salesOrder.ulid}/milestones`,
            queryKey: 'sales-orders',
            routeKey: 'ulid',
            successMessages: {
                bill: tr(
                    'page.sales_orders.milestone_billed',
                    'Milestone invoice created.',
                ),
            },
            failedMessage: tr(
                'page.sales_orders.milestone_bill_failed',
                'Failed to bill the milestone.',
            ),
            request: (_action, milestoneUlid) => ({
                method: 'post',
                url: `/api/sales-orders/${salesOrder.ulid}/milestones/${milestoneUlid}/bill`,
            }),
            onResponse: (body) => {
                const updated = (body as BillMilestoneResponse).sales_order;

                if (updated && onOrderUpdate) {
                    onOrderUpdate(updated);
                }
            },
        });

        const canBill =
            can('sales_order.edit') &&
            salesOrder.billing_mode === 'milestone' &&
            (salesOrder.status === 'confirmed' ||
                salesOrder.status === 'partially_billed' ||
                salesOrder.status === 'partially_delivered' ||
                salesOrder.status === 'delivered');

        const milestones = salesOrder.billing_milestones ?? [];

        return (
            <div className="space-y-2">
                <h3 className="text-sm font-medium">
                    {tr(
                        'form_fields.sales_orders.milestones_title',
                        'Billing Milestones',
                    )}
                </h3>
                <div className="overflow-x-auto rounded-md border">
                    <Table>
                        <TableHeader className="bg-muted text-muted-foreground">
                            <TableRow>
                                <TableHead>
                                    {tr(
                                        'form_fields.sales_orders.milestone_name',
                                        'Milestone',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr(
                                        'form_fields.sales_orders.milestone_percentage',
                                        'Percentage',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr(
                                        'form_fields.sales_orders.milestone_amount',
                                        'Amount',
                                    )}
                                </TableHead>
                                <TableHead>
                                    {tr('column.status', 'Status')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr('column.actions', 'Actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {milestones.map((milestone) => (
                                <TableRow key={milestone.id}>
                                    <TableCell>{milestone.name}</TableCell>
                                    <TableCell className="text-right">
                                        {milestone.percentage}%
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatAmount(milestone.amount)}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadgeLabel
                                            status={milestone.status}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {canBill &&
                                        milestone.status === 'pending' ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={processing}
                                                onClick={() => {
                                                    void run(milestone, 'bill');
                                                }}
                                            >
                                                {tr(
                                                    'page.sales_orders.bill_milestone',
                                                    'Bill Milestone',
                                                )}
                                            </Button>
                                        ) : null}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        );
    },
);

SalesOrderMilestoneBillingList.displayName = 'SalesOrderMilestoneBillingList';
