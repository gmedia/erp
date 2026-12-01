'use client';

import { MobileCardList } from '@/components/common/MobileCardList';
import { useTranslation } from '@/contexts/i18n-context';
import type { AssetDepreciationRun } from '@/types/asset-depreciation-run';
import { getCoreRowModel, useReactTable } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { useMemo } from 'react';
import { createAssetDepreciationRunColumns } from './AssetDepreciationRunColumns';

type AssetDepreciationRunsMobileCardListProps = {
    rows: AssetDepreciationRun[];
    isLoading: boolean;
    renderActions: (row: AssetDepreciationRun) => ReactNode;
    emptyState?: ReactNode;
};

export function AssetDepreciationRunsMobileCardList({
    rows,
    isLoading,
    renderActions,
    emptyState,
}: Readonly<AssetDepreciationRunsMobileCardListProps>) {
    const { t } = useTranslation();
    const columns = useMemo(() => createAssetDepreciationRunColumns(t), [t]);
    const table = useReactTable({
        data: rows,
        columns,
        getCoreRowModel: getCoreRowModel(),
        getRowId: (row) => String(row.id),
    });

    return (
        <MobileCardList<AssetDepreciationRun>
            table={table}
            isLoading={isLoading}
            renderActions={renderActions}
            emptyState={emptyState}
        />
    );
}
