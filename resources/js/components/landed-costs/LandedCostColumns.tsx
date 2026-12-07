'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { LandedCostRowActions } from '@/components/landed-costs/LandedCostRowActions';
import { ALLOCATION_METHOD_OPTIONS } from '@/components/landed-costs/landed-cost-helpers';
import { type LandedCost } from '@/types/landed-cost';
import {
    createCurrencyColumn,
    createDateColumn,
    createSelectColumn,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export type LandedCostColumnActions = {
    canView: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canPost: boolean;
    onView: (item: LandedCost) => void;
    onEdit: (item: LandedCost) => void;
    onDelete: (item: LandedCost) => void;
    onPosted: () => void;
};

const renderMethodCell = ({ row }: { row: { original: LandedCost } }) => {
    const option = ALLOCATION_METHOD_OPTIONS.find(
        ({ value }) => value === row.original.allocation_method,
    );

    return option ? (
        <LabelText label={{ key: option.key, fallback: option.fallback }} />
    ) : (
        <>{row.original.allocation_method}</>
    );
};

const renderGoodsReceiptCell = ({ row }: { row: { original: LandedCost } }) => (
    <div className="min-w-0">
        <div className="truncate font-medium text-foreground">
            {row.original.goods_receipt?.gr_number ?? '-'}
        </div>
        <div className="truncate text-xs text-muted-foreground">
            {row.original.branch?.name ?? ''}
        </div>
    </div>
);

export function createLandedCostColumns(
    actions: LandedCostColumnActions,
): ColumnDef<LandedCost>[] {
    return [
        createSelectColumn<LandedCost>(),
        createTextColumn<LandedCost>({
            accessorKey: 'landed_cost_number',
            label: {
                key: 'page.landed_costs.number',
                fallback: 'Landed Cost No.',
            },
            primary: true,
            mobile: 'title',
        }),
        {
            id: 'goods_receipt',
            accessorFn: (row) => row.goods_receipt?.gr_number ?? '',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.landed_costs.goods_receipt',
                        fallback: 'Goods Receipt',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.landed_costs.goods_receipt',
                    fallback: 'Goods Receipt',
                },
                mobile: 'subtitle',
                mobileLabel: {
                    key: 'page.landed_costs.goods_receipt',
                    fallback: 'Goods Receipt',
                },
            },
            enableSorting: false,
            cell: renderGoodsReceiptCell,
        },
        createDateColumn<LandedCost>({
            accessorKey: 'cost_date',
            label: {
                key: 'page.landed_costs.cost_date',
                fallback: 'Cost Date',
            },
            mobile: 'detail',
        }),
        {
            id: 'allocation_method',
            accessorKey: 'allocation_method',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.landed_costs.allocation_method',
                        fallback: 'Allocation Method',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.landed_costs.allocation_method',
                    fallback: 'Allocation Method',
                },
                mobile: 'detail',
                mobileLabel: {
                    key: 'page.landed_costs.allocation_method',
                    fallback: 'Allocation Method',
                },
            },
            enableSorting: false,
            cell: renderMethodCell,
        },
        createCurrencyColumn<LandedCost>({
            accessorKey: 'base_total_cost',
            label: {
                key: 'page.landed_costs.base_total_cost',
                fallback: 'Total (IDR)',
            },
            currency: 'IDR',
            mobile: 'detail',
        }),
        createStatusBadgeColumn<LandedCost>({
            accessorKey: 'status',
            label: { key: 'page.landed_costs.status', fallback: 'Status' },
            mobile: 'badge',
        }),
        {
            id: 'actions_custom',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <LandedCostRowActions
                    item={row.original}
                    canView={actions.canView}
                    canEdit={actions.canEdit}
                    canDelete={actions.canDelete}
                    canPost={actions.canPost}
                    onView={actions.onView}
                    onEdit={actions.onEdit}
                    onDelete={actions.onDelete}
                    onPosted={actions.onPosted}
                />
            ),
        },
    ];
}
