'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { MobileCardList } from '@/components/common/MobileCardList';
import { Checkbox } from '@/components/ui/checkbox';
import { useTranslation } from '@/contexts/i18n-context';
import type { JournalEntry } from '@/types/journal-entry';
import { getCoreRowModel, useReactTable } from '@tanstack/react-table';
import { AlertCircle } from 'lucide-react';
import { useMemo } from 'react';
import { createPostingJournalMobileColumns } from './PostingJournalMobileColumns';

type PostingJournalMobileCardListProps = {
    data: JournalEntry[];
    isLoading: boolean;
    canEdit: boolean;
    selectedIds: number[];
    onToggleSelection: (id: number) => void;
    onView: (item: JournalEntry) => void;
};

/**
 * Daftar Jurnal Posting sebagai kartu di ponsel. Memakai `MobileCardList`
 * bersama agar tampilan dan aksi konsisten dengan modul CRUD lain; pemilihan
 * baris dan aksi posting tetap tersedia dari kartu.
 */
export function PostingJournalMobileCardList({
    data,
    isLoading,
    canEdit,
    selectedIds,
    onToggleSelection,
    onView,
}: Readonly<PostingJournalMobileCardListProps>) {
    const { t } = useTranslation();
    const columns = useMemo(() => createPostingJournalMobileColumns(t), [t]);
    const table = useReactTable({
        data,
        columns,
        getCoreRowModel: getCoreRowModel(),
        getRowId: (row) => String(row.id),
    });

    return (
        <MobileCardList<JournalEntry>
            table={table}
            isLoading={isLoading}
            onView={onView}
            emptyState={
                <div className="flex flex-col items-center gap-2 opacity-70">
                    <AlertCircle className="h-10 w-10 text-muted-foreground" />
                    <p className="text-lg font-medium">
                        {t('postingJournals.emptyTitle')}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {t('postingJournals.emptyDescription')}
                    </p>
                </div>
            }
            renderActions={(item) => (
                <div className="flex items-center gap-1">
                    {canEdit && (
                        <Checkbox
                            checked={selectedIds.includes(item.id)}
                            onCheckedChange={() =>
                                onToggleSelection(item.id)
                            }
                            aria-label={`Select ${item.entry_number}`}
                        />
                    )}
                    <GenericActions item={item} onView={() => onView(item)} />
                </div>
            )}
        />
    );
}
