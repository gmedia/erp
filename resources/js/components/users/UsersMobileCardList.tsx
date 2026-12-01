'use client';

import { MobileCardList } from '@/components/common/MobileCardList';
import { useTranslation } from '@/contexts/i18n-context';
import { getCoreRowModel, useReactTable } from '@tanstack/react-table';
import { Users } from 'lucide-react';
import type { ReactNode } from 'react';
import { useMemo } from 'react';
import { createUsersColumns, type UserRow } from './UsersColumns';

type UsersMobileCardListProps = {
    rows: UserRow[];
    isLoading: boolean;
    renderActions: (row: UserRow) => ReactNode;
};

export function UsersMobileCardList({
    rows,
    isLoading,
    renderActions,
}: Readonly<UsersMobileCardListProps>) {
    const { t } = useTranslation();
    const columns = useMemo(() => createUsersColumns(t), [t]);
    const table = useReactTable({
        data: rows,
        columns,
        getCoreRowModel: getCoreRowModel(),
        getRowId: (row) => String(row.id),
    });

    return (
        <MobileCardList<UserRow>
            table={table}
            isLoading={isLoading}
            renderActions={renderActions}
            emptyState={
                <div className="flex flex-col items-center gap-2 opacity-70">
                    <Users className="h-10 w-10 text-muted-foreground" />
                    <p className="text-lg font-medium">
                        {t('users.empty_title')}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('users.empty_description')}
                    </p>
                </div>
            }
        />
    );
}
