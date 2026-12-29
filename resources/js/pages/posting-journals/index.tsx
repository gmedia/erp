'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import { createDateRangeFilterFields } from '@/components/common/filters';
import {
    buildStandalonePaginationView,
    StandaloneTablePage,
} from '@/components/common/StandaloneTablePage';
import { JournalEntryViewModal } from '@/components/journal-entries/JournalEntryViewModal';
import { createPostingJournalColumns } from '@/components/posting-journals/PostingJournalColumns';
import { PostingJournalMobileCardList } from '@/components/posting-journals/PostingJournalMobileCardList';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import { usePostingJournal } from '@/hooks/usePostingJournal';
import { BreadcrumbItem } from '@/types';
import { JournalEntry } from '@/types/journal-entry';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { CheckCircle2, Loader2, Search, X } from 'lucide-react';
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

const FILTER_FIELDS = createDateRangeFilterFields();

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
        filters,
        applyFilters,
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

    const columns = createPostingJournalColumns({
        t,
        canEdit,
        selectedIds,
        allSelected,
        onToggle: toggleSelection,
        onToggleAll: selectAll,
    });

    const selectionActions = (
        <>
            <Button
                variant="secondary"
                size="sm"
                onClick={clearSelection}
                disabled={selectedIds.length === 0 || isPosting}
            >
                <X className="h-4 w-4" />
                {t('postingJournals.clear')}
            </Button>
            {canEdit && (
                <Button
                    size="sm"
                    onClick={postSelected}
                    disabled={selectedIds.length === 0 || isPosting}
                >
                    {isPosting ? (
                        <Loader2 className="h-4 w-4 animate-spin" />
                    ) : (
                        <CheckCircle2 className="h-4 w-4" />
                    )}
                    {isPosting
                        ? t('postingJournals.posting')
                        : t('postingJournals.postSelected', {
                              count: String(selectedIds.length),
                          })}
                </Button>
            )}
        </>
    );

    return (
        <StandaloneTablePage
            title={t('page.posting_journals.title')}
            breadcrumbs={breadcrumbs}
            description={t('page.posting_journals.description')}
        >
            <div className="flex flex-col gap-3 rounded-xl bg-card p-4 sm:flex-row sm:items-center sm:justify-between">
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
                <>
                    <div className="flex flex-col gap-2">
                        <div className="relative">
                            <Search className="absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={searchQuery}
                                placeholder={t(
                                    'postingJournals.searchPlaceholder',
                                )}
                                className="rounded-lg pl-8"
                                onChange={(event) =>
                                    handleSearch(event.target.value)
                                }
                            />
                        </div>
                        <div className="flex flex-wrap items-center gap-2 [&_button]:h-11">
                            {selectionActions}
                        </div>
                    </div>
                    <PostingJournalMobileCardList
                        data={data}
                        isLoading={isLoading}
                        canEdit={canEdit}
                        selectedIds={selectedIds}
                        onToggleSelection={toggleSelection}
                        onView={openView}
                    />
                    <DataTablePagination
                        pagination={paginationView}
                        onPageChange={setPage}
                        onPageSizeChange={setPerPage}
                    />
                </>
            ) : (
                <DataTable<JournalEntry>
                    columns={columns}
                    data={data}
                    pagination={paginationView}
                    onPageChange={setPage}
                    onPageSizeChange={setPerPage}
                    filterValue={searchQuery}
                    onSearchChange={handleSearch}
                    searchPlaceholder={t('postingJournals.searchPlaceholder')}
                    filters={{
                        start_date: filters.start_date,
                        end_date: filters.end_date,
                    }}
                    filterFields={FILTER_FIELDS}
                    onFilterChange={applyFilters}
                    onResetFilters={() => {
                        handleSearch('');
                        applyFilters({});
                    }}
                    extraToolbarActions={selectionActions}
                    isLoading={isLoading}
                    emptyState={
                        <span className="flex flex-col gap-1">
                            <span className="font-medium text-foreground">
                                {t('postingJournals.emptyTitle')}
                            </span>
                            <span>{t('postingJournals.emptyDescription')}</span>
                        </span>
                    }
                    onView={openView}
                />
            )}

            <JournalEntryViewModal
                item={viewItem}
                open={viewOpen}
                onClose={() => setViewOpen(false)}
            />
        </StandaloneTablePage>
    );
}
