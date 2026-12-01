'use client';

import { MobileCardList } from '@/components/common/MobileCardList';
import { Sha256Field } from '@/components/mobile-app/Sha256Field';
import { useTranslation } from '@/contexts/i18n-context';
import type { MobileAppRelease } from '@/types/mobile-app';
import { getCoreRowModel, useReactTable } from '@tanstack/react-table';
import { Package } from 'lucide-react';
import { useMemo, type ReactNode } from 'react';
import { createMobileAppReleaseColumns } from './MobileAppReleaseColumns';

type MobileAppReleaseCardListProps = {
    rows: MobileAppRelease[];
    isLoading: boolean;
    renderActions: (row: MobileAppRelease) => ReactNode;
};

/**
 * Daftar rilis aplikasi sebagai kartu ponsel. Memakai `MobileCardList` bersama
 * untuk struktur kartu, lalu menambahkan SHA-256 utuh selebar kartu agar nilai
 * panjang tidak terpotong dan tidak melebarkan halaman.
 */
export function MobileAppReleaseCardList({
    rows,
    isLoading,
    renderActions,
}: Readonly<MobileAppReleaseCardListProps>) {
    const { t } = useTranslation();
    const columns = useMemo(() => createMobileAppReleaseColumns(t), [t]);
    const table = useReactTable({
        data: rows,
        columns,
        getCoreRowModel: getCoreRowModel(),
        getRowId: (row) => String(row.id),
    });

    return (
        <MobileCardList<MobileAppRelease>
            table={table}
            isLoading={isLoading}
            renderActions={renderActions}
            renderExtra={(release) => (
                <div className="space-y-1 border-t border-border/60 pt-2">
                    <p className="text-xs text-muted-foreground">
                        {t('mobileApp.sha256_label')}
                    </p>
                    <Sha256Field
                        value={release.sha256}
                        testIdPrefix="mobile-release-sha256"
                        className="items-start"
                    />
                </div>
            )}
            emptyState={
                <div className="flex flex-col items-center gap-2 opacity-70">
                    <Package className="h-10 w-10 text-muted-foreground" />
                    <p className="text-lg font-medium">
                        {t('mobileApp.empty_title')}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('mobileApp.empty_description')}
                    </p>
                </div>
            }
        />
    );
}
