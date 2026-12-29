'use client';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import {
    FinanceAmountCell,
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { getPostingJournalStatusVariant } from '@/components/posting-journals/PostingJournalMobileColumns';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import type { JournalEntry } from '@/types/journal-entry';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';

const label = (key: string, fallback: string) => ({
    key: `postingJournals.columns.${key}`,
    fallback,
});

interface PostingJournalColumnOptions {
    t: (key: string, params?: Record<string, string>) => string;
    canEdit: boolean;
    selectedIds: number[];
    allSelected: boolean;
    onToggle: (id: number) => void;
    onToggleAll: (checked: boolean | 'indeterminate') => void;
}

/** Kolom tabel desktop Jurnal Posting; ponsel memakai `PostingJournalMobileColumns`. */
export function createPostingJournalColumns({
    t,
    canEdit,
    selectedIds,
    allSelected,
    onToggle,
    onToggleAll,
}: Readonly<PostingJournalColumnOptions>): ColumnDef<JournalEntry>[] {
    const amount = (key: 'debit' | 'credit', fallback: string) =>
        financeColumn<JournalEntry>({
            id: key,
            label: label(key, fallback),
            accessorKey: key === 'debit' ? 'total_debit' : 'total_credit',
            mobile: 'detail',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatCurrencyByRegionalSettings(
                        key === 'debit' ? item.total_debit : item.total_credit,
                        { locale: FORMAT_LOCALE },
                    )}
                </FinanceAmountCell>
            ),
        });

    return [
        ...(canEdit
            ? [
                  {
                      id: 'select',
                      enableHiding: false,
                      header: () => (
                          <Checkbox
                              checked={allSelected}
                              onCheckedChange={onToggleAll}
                              aria-label={t('postingJournals.selectAll')}
                          />
                      ),
                      cell: ({ row }) => (
                          <Checkbox
                              checked={selectedIds.includes(row.original.id)}
                              onCheckedChange={() => onToggle(row.original.id)}
                              aria-label={t('postingJournals.selectRow', {
                                  number: row.original.entry_number,
                              })}
                          />
                      ),
                  } satisfies ColumnDef<JournalEntry>,
              ]
            : []),
        financeColumn<JournalEntry>({
            id: 'journal',
            label: label('journal', 'Journal'),
            accessorKey: 'entry_number',
            mobile: 'title',
            identity: true,
            cell: (item) => (
                <div className="max-w-xl min-w-0">
                    <p className="font-medium">
                        {item.entry_number}{' '}
                        <span className="text-xs font-normal text-muted-foreground">
                            {formatDateByRegionalSettings(item.entry_date)}
                        </span>
                    </p>
                    <p
                        className="truncate text-xs text-muted-foreground"
                        title={item.description}
                    >
                        {item.description}
                    </p>
                </div>
            ),
        }),
        financeColumn<JournalEntry>({
            id: 'lines',
            label: label('lines', 'Lines'),
            accessorFn: (item) => item.lines.length,
            mobile: 'detail',
            cell: (item) => (
                <div className="max-w-64 min-w-0">
                    <p>
                        {t('postingJournals.linesCount', {
                            count: formatNumberByRegionalSettings(
                                item.lines.length,
                            ),
                        })}
                    </p>
                    <p className="truncate text-xs text-muted-foreground">
                        {item.lines
                            .slice(0, 2)
                            .map(
                                (line) =>
                                    line.account_name || line.account_code,
                            )
                            .filter(Boolean)
                            .join(' • ')}
                    </p>
                </div>
            ),
        }),
        amount('debit', 'Debit'),
        amount('credit', 'Credit'),
        financeColumn<JournalEntry>({
            id: 'status',
            label: label('status', 'Status'),
            accessorKey: 'status',
            mobile: 'badge',
            cell: (item) => (
                <Badge
                    variant={getPostingJournalStatusVariant(item.status)}
                    className="capitalize"
                >
                    <StatusText status={item.status} />
                </Badge>
            ),
        }),
        financeActionsColumn<JournalEntry>(),
    ];
}
