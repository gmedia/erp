'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import {
    buildStandalonePaginationView,
    StandaloneTablePage,
    TableEmptyStateRow,
    TableLoadingRow,
} from '@/components/common/StandaloneTablePage';
import { StatusText } from '@/components/common/StatusBadgeLabel';
import { JournalEntryViewModal } from '@/components/journal-entries/JournalEntryViewModal';
import { PostingJournalMobileCardList } from '@/components/posting-journals/PostingJournalMobileCardList';
import { getPostingJournalStatusVariant } from '@/components/posting-journals/PostingJournalMobileColumns';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import { usePostingJournal } from '@/hooks/usePostingJournal';
import { BreadcrumbItem } from '@/types';
import { JournalEntry } from '@/types/journal-entry';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { AlertCircle, CheckCircle2, Loader2, Search, X } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
    {
        title: 'Posting Journals',
        titleKey: 'menu.posting_journal',
        href: '/posting-journals',
    },
];

// Kept as a child: `actions` renders outside the AppI18nProvider scope.
function PostingJournalSearchInput({
    value,
    onChange,
}: Readonly<{ value: string; onChange: (value: string) => void }>) {
    const { t } = useTranslation();

    return (
        <Input
            value={value}
            placeholder={t('postingJournals.searchPlaceholder')}
            className="pl-9"
            onChange={(e) => onChange(e.target.value)}
        />
    );
}

export default function Index() {
    const { t } = useTranslation();
    const {
        data,
        meta,
        isLoading,
        selectedIds,
        toggleSelection,
        selectAll,
        clearSelection,
        postSelected,
        isPosting,
        handleSearch,
        searchQuery,
        setPage,
        setPerPage,
    } = usePostingJournal();

    const [viewItem, setViewItem] = useState<JournalEntry | null>(null);
    const [viewOpen, setViewOpen] = useState(false);
    const isMobile = useIsMobile();

    const { can } = usePermissions();
    const canEdit = can('posting_journal.edit');

    const openView = (item: JournalEntry) => {
        setViewItem(item);
        setViewOpen(true);
    };

    const allSelected = data.length > 0 && selectedIds.length === data.length;

    const pageTotals = useMemo(() => {
        const totals = data.reduce(
            (acc, item) => {
                acc.debit += item.total_debit;
                acc.credit += item.total_credit;
                return acc;
            },
            { debit: 0, credit: 0 },
        );

        const selectedSet = new Set(selectedIds);
        const selectedTotals = data.reduce(
            (acc, item) => {
                if (!selectedSet.has(item.id)) return acc;
                acc.debit += item.total_debit;
                acc.credit += item.total_credit;
                return acc;
            },
            { debit: 0, credit: 0 },
        );

        return { totals, selectedTotals };
    }, [data, selectedIds]);

    const paginationView = buildStandalonePaginationView(meta, data.length);
    const { from, to } = paginationView;

    let tableBodyContent: React.ReactNode;
    if (isLoading) {
        tableBodyContent = (
            <TableLoadingRow
                colSpan={7}
                icon={<Loader2 className="h-8 w-8 animate-spin text-primary" />}
                message={t('postingJournals.loading')}
            />
        );
    } else if (data.length === 0) {
        tableBodyContent = (
            <TableEmptyStateRow
                colSpan={7}
                icon={
                    <AlertCircle className="h-10 w-10 text-muted-foreground" />
                }
                title={t('postingJournals.emptyTitle')}
                description={t('postingJournals.emptyDescription')}
            />
        );
    } else {
        tableBodyContent = data.map((item) => {
            const preview = item.lines
                .slice(0, 2)
                .map((l) => l.account_name || l.account_code || 'Line')
                .filter(Boolean)
                .join(' • ');

            return (
                <TableRow key={item.id} className="hover:bg-muted/50">
                    <TableCell className="pt-4 align-top">
                        {canEdit && (
                            <Checkbox
                                checked={selectedIds.includes(item.id)}
                                onCheckedChange={() => toggleSelection(item.id)}
                                aria-label={`Select ${item.entry_number}`}
                            />
                        )}
                    </TableCell>

                    <TableCell>
                        <div className="flex flex-col gap-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-mono font-semibold text-primary">
                                    {item.entry_number}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {formatDateByRegionalSettings(
                                        item.entry_date,
                                    )}
                                </span>
                            </div>
                            <div className="line-clamp-2 text-sm text-muted-foreground">
                                {item.description}
                            </div>
                        </div>
                    </TableCell>

                    <TableCell className="pt-4 align-top">
                        <div className="flex flex-col gap-1">
                            <div className="text-sm font-medium">
                                {t('postingJournals.linesCount', {
                                    count: formatNumberByRegionalSettings(
                                        item.lines.length,
                                    ),
                                })}
                            </div>
                            {preview.length > 0 && (
                                <div className="line-clamp-2 text-xs text-muted-foreground">
                                    {preview}
                                </div>
                            )}
                        </div>
                    </TableCell>

                    <TableCell className="pt-4 text-right align-top tabular-nums">
                        {formatCurrencyByRegionalSettings(item.total_debit, {
                            locale: FORMAT_LOCALE,
                        })}
                    </TableCell>
                    <TableCell className="pt-4 text-right align-top tabular-nums">
                        {formatCurrencyByRegionalSettings(item.total_credit, {
                            locale: FORMAT_LOCALE,
                        })}
                    </TableCell>

                    <TableCell className="pt-4 text-center align-top">
                        <Badge
                            variant={getPostingJournalStatusVariant(
                                item.status,
                            )}
                            className="capitalize"
                        >
                            <StatusText status={item.status} />
                        </Badge>
                    </TableCell>

                    <TableCell className="sticky right-0 z-20 bg-background pt-3 text-right align-top">
                        <div className="flex justify-end">
                            <GenericActions
                                item={item}
                                onView={() => {
                                    openView(item);
                                }}
                            />
                        </div>
                    </TableCell>
                </TableRow>
            );
        });
    }

    return (
        <StandaloneTablePage
            title={t('page.posting_journals.title')}
            breadcrumbs={breadcrumbs}
            description={t('page.posting_journals.description')}
            actions={
                <>
                    <div className="relative sm:w-80">
                        <Search className="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                        <PostingJournalSearchInput
                            value={searchQuery}
                            onChange={handleSearch}
                        />
                    </div>

                    <div className="flex items-center gap-2">
                        <Button
                            variant="outline"
                            onClick={clearSelection}
                            disabled={selectedIds.length === 0 || isPosting}
                        >
                            <X className="mr-2 h-4 w-4" />
                            {t('postingJournals.clear')}
                        </Button>
                        {canEdit && (
                            <Button
                                onClick={postSelected}
                                disabled={selectedIds.length === 0 || isPosting}
                            >
                                {isPosting ? (
                                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="mr-2 h-4 w-4" />
                                )}
                                {isPosting
                                    ? t('postingJournals.posting')
                                    : t('postingJournals.postSelected', {
                                          count: String(selectedIds.length),
                                      })}
                            </Button>
                        )}
                    </div>
                </>
            }
        >
            <div className="flex flex-col gap-3 rounded-md border bg-muted/20 p-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                    <div>
                        <span className="text-muted-foreground">
                            {t('postingJournals.summary.draftJournals')}
                        </span>{' '}
                        <span className="font-medium text-foreground">
                            {formatNumberByRegionalSettings(meta.total)}
                        </span>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            {t('postingJournals.summary.showing')}
                        </span>{' '}
                        <span className="font-medium text-foreground">
                            {formatNumberByRegionalSettings(from)}–
                            {formatNumberByRegionalSettings(to)}
                        </span>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            {t('postingJournals.summary.pageTotals')}
                        </span>{' '}
                        <span className="font-medium text-foreground">
                            {formatCurrencyByRegionalSettings(
                                pageTotals.totals.debit,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}{' '}
                            /{' '}
                            {formatCurrencyByRegionalSettings(
                                pageTotals.totals.credit,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        </span>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                    <div>
                        <span className="text-muted-foreground">
                            {t('postingJournals.summary.selected')}
                        </span>{' '}
                        <span className="font-medium text-foreground">
                            {formatNumberByRegionalSettings(selectedIds.length)}
                        </span>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            {t('postingJournals.summary.selectedTotals')}
                        </span>{' '}
                        <span className="font-medium text-foreground">
                            {formatCurrencyByRegionalSettings(
                                pageTotals.selectedTotals.debit,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}{' '}
                            /{' '}
                            {formatCurrencyByRegionalSettings(
                                pageTotals.selectedTotals.credit,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        </span>
                    </div>
                </div>
            </div>

            {selectedIds.length > 0 && (
                <Alert>
                    <AlertTitle>
                        {t('postingJournals.selectionActive')}
                    </AlertTitle>
                    <AlertDescription>
                        {t('postingJournals.selectionDescription', {
                            count: formatNumberByRegionalSettings(
                                selectedIds.length,
                            ),
                        })}
                    </AlertDescription>
                </Alert>
            )}

            {isMobile ? (
                <PostingJournalMobileCardList
                    data={data}
                    isLoading={isLoading}
                    canEdit={canEdit}
                    selectedIds={selectedIds}
                    onToggleSelection={toggleSelection}
                    onView={openView}
                />
            ) : (
                <Table>
                    <TableHeader className="[&_th]:text-muted-foreground">
                        <TableRow>
                            <TableHead className="w-[52px]">
                                {canEdit && (
                                    <Checkbox
                                        checked={allSelected}
                                        onCheckedChange={selectAll}
                                        aria-label="Select all"
                                    />
                                )}
                            </TableHead>
                            <TableHead>Journal</TableHead>
                            <TableHead className="w-[220px]">Lines</TableHead>
                            <TableHead className="text-right tabular-nums">
                                Debit
                            </TableHead>
                            <TableHead className="text-right tabular-nums">
                                Credit
                            </TableHead>
                            <TableHead className="text-center">
                                Status
                            </TableHead>
                            <TableHead className="sticky right-0 z-20 w-[60px] bg-background text-right">
                                <span className="sr-only">Actions</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>{tableBodyContent}</TableBody>
                </Table>
            )}

            <DataTablePagination
                pagination={paginationView}
                onPageChange={setPage}
                onPageSizeChange={setPerPage}
            />

            <JournalEntryViewModal
                item={viewItem}
                open={viewOpen}
                onClose={() => setViewOpen(false)}
            />
        </StandaloneTablePage>
    );
}
