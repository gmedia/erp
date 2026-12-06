'use client';

import { LabelText } from '@/components/common/TranslatedText';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createCurrencyColumn,
    createDateColumn,
    createOptionalRelationColumn,
    createSelectColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export interface ProductPriceRelation {
    id: number;
    name: string | null;
}

export interface ProductPrice {
    id: number;
    ulid?: string;
    product: { id: number; name: string; code: string | null } | null;
    customer_category: ProductPriceRelation | null;
    branch: ProductPriceRelation | null;
    company_id: number | null;
    price: string;
    min_qty: string;
    currency: string;
    is_tax_inclusive: boolean;
    priority: number;
    is_active: boolean;
    effective_from: string;
    effective_until: string | null;
    created_at: string;
    updated_at: string;
}

export const productPriceColumns: ColumnDef<ProductPrice>[] = [
    createSelectColumn<ProductPrice>(),
    {
        id: 'product',
        accessorFn: (row) => row.product?.name ?? '',
        header: () => (
            <LabelText label={{ key: 'column.product', fallback: 'Product' }} />
        ),
        meta: {
            headerLabel: { key: 'column.product', fallback: 'Product' },
            mobile: 'title',
            mobileLabel: { key: 'column.product', fallback: 'Product' },
        },
        enableSorting: false,
        cell: ({ row }) => (
            <div className="max-w-56 min-w-0">
                <div className="truncate font-medium text-foreground">
                    {row.original.product?.name ?? '-'}
                </div>
                {row.original.product?.code ? (
                    <div className="truncate text-xs text-muted-foreground">
                        {row.original.product.code}
                    </div>
                ) : null}
            </div>
        ),
    },
    createOptionalRelationColumn<ProductPrice>({
        id: 'customer_category',
        label: { key: 'column.category', fallback: 'Category' },
        mobile: 'subtitle',
        relation: (row) => row.customer_category,
        wildcard: { key: 'filter.all_categories', fallback: 'All Categories' },
    }),
    createOptionalRelationColumn<ProductPrice>({
        id: 'branch',
        label: { key: 'column.branch', fallback: 'Branch' },
        mobile: 'hidden',
        relation: (row) => row.branch,
        wildcard: { key: 'filter.all_branches', fallback: 'All Branches' },
    }),
    createCurrencyColumn<ProductPrice>({
        accessorKey: 'price',
        label: { key: 'column.price', fallback: 'Price' },
        currency: 'IDR',
        mobile: 'amount',
    }),
    createDateColumn<ProductPrice>({
        accessorKey: 'effective_from',
        label: { key: 'column.effective_from', fallback: 'Effective From' },
        mobile: 'detail',
    }),
    createDateColumn<ProductPrice>({
        accessorKey: 'effective_until',
        label: { key: 'column.effective_until', fallback: 'Effective Until' },
        mobile: 'hidden',
    }),
    createActiveStatusColumn<ProductPrice>(),
    createActionsColumn<ProductPrice>(),
];
