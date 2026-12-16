'use client';

import { ManufacturingStatusBadge } from '@/components/manufacturing/manufacturing-ui';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export function manufacturingIdentityColumn<T>(
    accessorKey: keyof T & string,
    label: string,
): ColumnDef<T> {
    return {
        accessorKey,
        header: label,
        meta: {
            headerLabel: label,
            identity: true,
            mobile: 'title',
            mobileLabel: label,
        },
        cell: ({ row }) => (
            <div className="font-medium text-foreground">
                {String(row.original[accessorKey])}
            </div>
        ),
    };
}

export function manufacturingNameColumn<T extends { name: string }>(
    label: string,
    maxWidthClassName = 'max-w-56',
): ColumnDef<T> {
    return {
        accessorKey: 'name',
        header: label,
        meta: {
            headerLabel: label,
            mobile: 'subtitle',
            mobileLabel: label,
        },
        cell: ({ row }) => (
            <div
                className={`${maxWidthClassName} truncate`}
                title={row.original.name}
            >
                {row.original.name}
            </div>
        ),
    };
}

export function manufacturingNumericColumn<T>(
    id: string,
    label: string,
    value: (row: T) => ReactNode,
): ColumnDef<T> {
    return {
        id,
        header: () => <div className="text-right">{label}</div>,
        meta: {
            headerLabel: label,
            numeric: true,
            mobile: 'detail',
            mobileLabel: label,
        },
        cell: ({ row }) => (
            <div className="text-right tabular-nums">{value(row.original)}</div>
        ),
    };
}

export function manufacturingActiveColumn<T extends { is_active: boolean }>(
    label: string,
): ColumnDef<T> {
    return {
        id: 'is_active',
        header: label,
        meta: {
            headerLabel: label,
            mobile: 'badge',
            mobileLabel: label,
        },
        cell: ({ row }) => (
            <ManufacturingStatusBadge
                status={row.original.is_active ? 'active' : 'inactive'}
            />
        ),
    };
}
