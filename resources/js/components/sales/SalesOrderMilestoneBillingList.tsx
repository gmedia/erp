import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { Button } from '@/components/ui/button';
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
}

type MilestoneAction = 'bill';

/**
 * Daftar termin milestone dengan aksi tagih. URL memakai `ulid` termin dan SO (Rule 10).
 */
export const SalesOrderMilestoneBillingList = React.memo(
    ({ salesOrder, formatAmount }: SalesOrderMilestoneBillingListProps) => {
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
        });

        const canBill =
            can('sales_order.edit') &&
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
                    <table className="w-full text-sm">
                        <thead className="bg-muted text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 text-left">
                                    {tr(
                                        'form_fields.sales_orders.milestone_name',
                                        'Milestone',
                                    )}
                                </th>
                                <th className="px-3 py-2 text-right">
                                    {tr(
                                        'form_fields.sales_orders.milestone_percentage',
                                        'Percentage',
                                    )}
                                </th>
                                <th className="px-3 py-2 text-right">
                                    {tr(
                                        'form_fields.sales_orders.milestone_amount',
                                        'Amount',
                                    )}
                                </th>
                                <th className="px-3 py-2 text-left">
                                    {tr('column.status', 'Status')}
                                </th>
                                <th className="px-3 py-2 text-right">
                                    {tr('column.actions', 'Actions')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {milestones.map((milestone) => (
                                <tr key={milestone.id} className="border-t">
                                    <td className="px-3 py-2">
                                        {milestone.name}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {milestone.percentage}%
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {formatAmount(milestone.amount)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <StatusBadgeLabel
                                            status={milestone.status}
                                        />
                                    </td>
                                    <td className="px-3 py-2 text-right">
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
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        );
    },
);

SalesOrderMilestoneBillingList.displayName = 'SalesOrderMilestoneBillingList';
