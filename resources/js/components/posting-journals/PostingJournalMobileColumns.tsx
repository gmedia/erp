'use client';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import type { JournalEntry } from '@/types/journal-entry';
import { createCurrencyColumn, createTextColumn } from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';

type Translate = (key: string, params?: Record<string, string>) => string;

const JOURNAL_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.journal',
    fallback: 'Journal',
};
const DESCRIPTION_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.description',
    fallback: 'Description',
};
const LINES_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.lines',
    fallback: 'Lines',
};
const DEBIT_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.debit',
    fallback: 'Debit',
};
const CREDIT_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.credit',
    fallback: 'Credit',
};
const DATE_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.date',
    fallback: 'Date',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'postingJournals.columns.status',
    fallback: 'Status',
};

export function getPostingJournalStatusVariant(status: JournalEntry['status']) {
    if (status === 'posted') return 'default';
    if (status === 'void') return 'destructive';
    return 'secondary';
}

function linePreview(item: JournalEntry): string {
    return item.lines
        .slice(0, 2)
        .map((line) => line.account_name || line.account_code || 'Line')
        .filter(Boolean)
        .join(' • ');
}

/**
 * Kolom daftar Jurnal Posting untuk kartu ponsel. Nomor jurnal menjadi judul,
 * deskripsi menjadi subjudul, status menjadi badge, total debit menjadi nominal
 * utama, sedangkan total kredit, jumlah baris, dan tanggal menjadi detail.
 * Definisi memakai helper kolom bersama agar tidak menduplikasi blok builder.
 */
export function createPostingJournalMobileColumns(
    t: Translate,
): ColumnDef<JournalEntry>[] {
    return [
        createTextColumn<JournalEntry>({
            accessorKey: 'entry_number',
            label: JOURNAL_LABEL,
            primary: true,
            mobile: 'title',
            enableSorting: false,
        }),
        createTextColumn<JournalEntry>({
            accessorKey: 'description',
            label: DESCRIPTION_LABEL,
            mobile: 'subtitle',
            enableSorting: false,
        }),
        {
            id: 'status',
            meta: mobileCardMeta('badge', STATUS_LABEL),
            cell: ({ row }) => (
                <Badge
                    variant={getPostingJournalStatusVariant(
                        row.original.status,
                    )}
                    className="capitalize"
                >
                    <StatusText status={row.original.status} />
                </Badge>
            ),
        },
        {
            accessorKey: 'total_debit',
            meta: mobileCardMeta('amount', DEBIT_LABEL),
            enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-baseline justify-end gap-1.5">
                    <span className="text-xs font-normal text-muted-foreground">
                        <LabelText label={DEBIT_LABEL} />
                    </span>
                    <span className="tabular-nums">
                        {formatCurrencyByRegionalSettings(
                            row.original.total_debit,
                            { locale: FORMAT_LOCALE },
                        )}
                    </span>
                </div>
            ),
        },
        createCurrencyColumn<JournalEntry>({
            accessorKey: 'total_credit',
            label: CREDIT_LABEL,
            mobile: 'detail',
            locale: FORMAT_LOCALE,
            enableSorting: false,
        }),
        {
            id: 'lines',
            meta: mobileCardMeta('detail', LINES_LABEL),
            cell: ({ row }) => {
                const preview = linePreview(row.original);
                return (
                    <div className="flex min-w-0 flex-col items-end gap-0.5">
                        <span className="font-medium">
                            {t('postingJournals.linesCount', {
                                count: formatNumberByRegionalSettings(
                                    row.original.lines.length,
                                ),
                            })}
                        </span>
                        {preview.length > 0 && (
                            <span className="max-w-[12rem] truncate text-[11px] text-muted-foreground">
                                {preview}
                            </span>
                        )}
                    </div>
                );
            },
        },
        {
            id: 'entry_date',
            meta: mobileCardMeta('detail', DATE_LABEL),
            cell: ({ row }) => (
                <span>
                    {formatDateByRegionalSettings(row.original.entry_date)}
                </span>
            ),
        },
    ];
}
