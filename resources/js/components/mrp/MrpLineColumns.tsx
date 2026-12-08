'use client';

import { LabelText } from '@/components/common/TranslatedText';
import type { MrpRunLineItem } from '@/types/manufacturing-mrp';
import { createNumberColumn } from '@/utils/columns';
import { mobileCardMeta, withMobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import { MrpActionBadge } from './MrpActionBadge';
import {
    productionOrderSearchPath,
    purchaseRequestSearchPath,
} from './mrp-helpers';

const label = (key: string, fallback: string) => ({ key, fallback });

/** Kolom angka 4 desimal; kuantitas MRP berskala 4 sehingga ditampilkan apa adanya (maks 4). */
function quantityColumn(
    accessorKey: keyof MrpRunLineItem,
    text: string,
    fallback: string,
    mobile?: 'detail' | 'amount',
): ColumnDef<MrpRunLineItem> {
    return createNumberColumn<MrpRunLineItem>({
        accessorKey,
        label: label(`page.mrp.column.${text}`, fallback),
        enableSorting: false,
        maximumFractionDigits: 4,
        ...(mobile ? { mobile } : {}),
    });
}

function DraftLinks({ line }: Readonly<{ line: MrpRunLineItem }>) {
    const request = line.generated_purchase_request;
    const order = line.generated_production_order;

    if (!request && !order) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <div className="flex flex-col gap-0.5">
            {request ? (
                <Link
                    className="truncate text-primary underline underline-offset-2"
                    to={purchaseRequestSearchPath(request.pr_number)}
                >
                    {request.pr_number}
                </Link>
            ) : null}
            {order ? (
                <Link
                    className="truncate text-primary underline underline-offset-2"
                    to={productionOrderSearchPath(order.order_number)}
                >
                    {order.order_number}
                </Link>
            ) : null}
        </div>
    );
}

export function createMrpLineColumns(): ColumnDef<MrpRunLineItem>[] {
    return [
        withMobileCardMeta(
            {
                id: 'product',
                accessorFn: (row) => row.product.name,
                header: () => (
                    <LabelText
                        label={label('page.mrp.column.product', 'Product')}
                    />
                ),
                cell: ({ row }) => (
                    <div className="max-w-56 min-w-0">
                        <div
                            className="truncate font-medium"
                            title={row.original.product.name}
                        >
                            {row.original.product.name}
                        </div>
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.product.code}
                        </div>
                    </div>
                ),
            },
            'title',
        ),
        withMobileCardMeta(
            {
                id: 'warehouse',
                accessorFn: (row) => row.warehouse.name,
                header: () => (
                    <LabelText
                        label={label('page.mrp.column.warehouse', 'Warehouse')}
                    />
                ),
                cell: ({ row }) => (
                    <div
                        className="max-w-40 truncate"
                        title={row.original.warehouse.name}
                    >
                        {row.original.warehouse.name}
                    </div>
                ),
            },
            'subtitle',
        ),
        quantityColumn(
            'gross_demand_qty',
            'gross_demand',
            'Gross Demand',
            'detail',
        ),
        quantityColumn('on_hand_qty', 'on_hand', 'On Hand', 'detail'),
        quantityColumn('reserved_qty', 'reserved', 'Reserved'),
        quantityColumn('inbound_po_qty', 'inbound_po', 'Inbound PO'),
        quantityColumn('inbound_mo_qty', 'inbound_mo', 'Inbound MO'),
        quantityColumn('min_qty', 'min_qty', 'Min Qty'),
        quantityColumn(
            'net_shortage_qty',
            'net_shortage',
            'Net Shortage',
            'amount',
        ),
        {
            id: 'recommended_action',
            accessorFn: (row) => row.recommended_action,
            header: () => (
                <LabelText
                    label={label(
                        'page.mrp.column.recommendation',
                        'Recommendation',
                    )}
                />
            ),
            meta: mobileCardMeta(
                'badge',
                label('page.mrp.column.recommendation', 'Recommendation'),
            ),
            cell: ({ row }) => (
                <MrpActionBadge action={row.original.recommended_action} />
            ),
        },
        withMobileCardMeta(
            {
                id: 'drafts',
                enableSorting: false,
                header: () => (
                    <LabelText
                        label={label(
                            'page.mrp.column.drafts',
                            'Draft Documents',
                        )}
                    />
                ),
                cell: ({ row }) => <DraftLinks line={row.original} />,
            },
            'detail',
            label('page.mrp.column.drafts', 'Draft Documents'),
        ),
    ];
}
