'use client';

import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

export interface PortalTableColumn<T> {
    key: string;
    header: string;
    className?: string;
    cell: (row: T) => ReactNode;
}

interface PortalRecordTableProps<T extends object> {
    rows: T[];
    columns: PortalTableColumn<T>[];
    getRowKey: (row: T) => string;
    onView?: (row: T) => void;
    isLoading?: boolean;
    emptyLabel?: string;
    testId: string;
}

/**
 * Tabel daftar/detail portal pelanggan. Aksi "Lihat" memakai ULID (Rule 10),
 * bukan `id` numerik di URL.
 */
export function PortalRecordTable<T extends object>({
    rows,
    columns,
    getRowKey,
    onView,
    isLoading = false,
    emptyLabel,
    testId,
}: Readonly<PortalRecordTableProps<T>>) {
    const { t } = useTranslation();

    if (isLoading) {
        return (
            <div className="space-y-2" data-testid={`${testId}-loading`}>
                {[0, 1, 2].map((index) => (
                    <Skeleton key={index} className="h-12 w-full" />
                ))}
            </div>
        );
    }

    if (rows.length === 0) {
        return (
            <p
                className="py-8 text-center text-sm text-muted-foreground"
                data-testid={`${testId}-empty`}
            >
                {emptyLabel ?? t('portal_ui.empty')}
            </p>
        );
    }

    return (
        <div
            className="overflow-x-auto rounded-xl bg-card"
            data-testid={testId}
        >
            <Table>
                <TableHeader>
                    <TableRow>
                        {columns.map((column) => (
                            <TableHead
                                key={column.key}
                                className={column.className}
                            >
                                {column.header}
                            </TableHead>
                        ))}
                        {onView ? (
                            <TableHead className="w-20 text-right">
                                {t('portal_ui.view')}
                            </TableHead>
                        ) : null}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((row) => (
                        <TableRow key={getRowKey(row)}>
                            {columns.map((column) => (
                                <TableCell
                                    key={column.key}
                                    className={cn('py-3', column.className)}
                                >
                                    {column.cell(row)}
                                </TableCell>
                            ))}
                            {onView ? (
                                <TableCell className="text-right">
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        data-testid={`${testId}-view-${getRowKey(row)}`}
                                        onClick={() => onView(row)}
                                    >
                                        {t('portal_ui.view')}
                                    </Button>
                                </TableCell>
                            ) : null}
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
