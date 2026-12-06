'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { type ColumnDef } from '@tanstack/react-table';
import { LotSerialStatusBadge } from './LotSerialStatusBadge';

type LotSerialKind = 'lot' | 'serial';

export function createLotSerialTitleColumn<
    T extends { product: { code: string } | null },
>({
    id,
    label,
    title,
}: {
    id: string;
    label: { key: string; fallback: string };
    title: (row: T) => string;
}): ColumnDef<T> {
    return {
        id,
        accessorFn: title,
        header: () => <LabelText label={label} />,
        meta: {
            headerLabel: label,
            mobile: 'title',
            mobileLabel: label,
        },
        cell: ({ row }) => (
            <div className="min-w-0">
                <div className="truncate font-medium text-foreground">
                    {title(row.original)}
                </div>
                <div className="truncate text-xs text-muted-foreground">
                    {row.original.product?.code ?? ''}
                </div>
            </div>
        ),
    };
}

export function createLotSerialStatusColumn<T extends { status: string }>(
    kind: LotSerialKind,
): ColumnDef<T> {
    const label = { key: 'column.status', fallback: 'Status' };

    return {
        id: 'status',
        accessorKey: 'status',
        header: () => <LabelText label={label} />,
        meta: {
            headerLabel: label,
            mobileLabel: label,
            mobile: 'detail',
        },
        enableSorting: false,
        cell: ({ row }) => (
            <LotSerialStatusBadge kind={kind} status={row.original.status} />
        ),
    };
}
