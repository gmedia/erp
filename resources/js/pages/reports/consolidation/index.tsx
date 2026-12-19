import { PageHeader } from '@/components/common/PageHeader';
import { ConsolidationEliminationDialog } from '@/components/consolidation/ConsolidationEliminationDialog';
import { ConsolidationLockDialog } from '@/components/consolidation/ConsolidationLockDialog';
import { ConsolidationRunDialog } from '@/components/consolidation/ConsolidationRunDialog';
import { ConsolidationRunSelector } from '@/components/consolidation/ConsolidationRunSelector';
import { ConsolidationRunToolbar } from '@/components/consolidation/ConsolidationRunToolbar';
import { ConsolidationStatusBanners } from '@/components/consolidation/ConsolidationStatusBanners';
import { ConsolidationWorkspaceContent } from '@/components/consolidation/ConsolidationWorkspaceContent';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useConsolidationActions,
    useConsolidationRun,
    useConsolidationRuns,
} from '@/hooks/useConsolidationRuns';
import { useExport } from '@/hooks/useExport';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    ConsolidationRunSummary,
    ConsolidationStatementKey,
} from '@/types/consolidation';
import { useQuery } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

const FALLBACK_BOOK_CODES = ['STATUTORY', 'IFRS', 'TAX'];

interface AccountingBookOption {
    code: string;
    name?: string | null;
    is_active: boolean;
}

function fallbackBookLabel(code: string, locale: string): string {
    if (code === 'IFRS') {
        return 'IFRS';
    }

    if (code === 'TAX') {
        return locale === 'id' ? 'Pajak' : 'Tax';
    }

    if (code === 'STATUTORY') {
        return locale === 'id' ? 'Statutori (PSAK)' : 'Statutory';
    }

    return code;
}

type RunWithBookCode = ConsolidationRunSummary & { book_code?: string };

function resolveConsolidationPermissions(can: (name: string) => boolean) {
    const canView = can('view_all_companies') && can('consolidation_report');
    const canRun = canView && can('consolidation_report.run');
    // Dialog Run memuat lookup perusahaan, tahun fiskal, dan mata uang: tanpa izin itu hasilnya 403 diam-diam.
    const canCreateRun =
        canRun && can('company') && can('fiscal_year') && can('currency');

    return { canView, canRun, canCreateRun };
}

export default function ConsolidationReportPage() {
    const { t, locale } = useTranslation();
    const { can } = usePermissions();
    const [searchParams, setSearchParams] = useSearchParams();
    const selectedUlid = searchParams.get('run');
    const [statement, setStatement] =
        useState<ConsolidationStatementKey>('trial_balance');
    const [runDialogOpen, setRunDialogOpen] = useState(false);
    const [eliminationDialogOpen, setEliminationDialogOpen] = useState(false);
    const [lockConfirmOpen, setLockConfirmOpen] = useState(false);
    const [bookCode, setBookCode] = useState('STATUTORY');

    const p = (key: string) => t(`page.consolidation_reports.${key}`);
    // Backend: seluruh rute butuh `view_all_companies` + `consolidation_report`; aksi tulis butuh
    // `consolidation_report.run`. Tanpa izin, tidak ada query yang dijalankan (tanpa 403 / toast).
    const { canView, canRun, canCreateRun } =
        resolveConsolidationPermissions(can);

    const booksQuery = useQuery<AccountingBookOption[]>({
        queryKey: ['consolidation-accounting-books'],
        enabled: canView && can('accounting_book'),
        queryFn: async () => {
            const response = await axios.get('/api/accounting-books');

            return (
                (response.data as { data?: AccountingBookOption[] }).data ?? []
            );
        },
    });
    const bookCodeOptions = Array.from(
        new Set([
            ...FALLBACK_BOOK_CODES,
            ...(booksQuery.data ?? []).map((book) => book.code),
        ]),
    );
    const bookNameByCode = new Map(
        (booksQuery.data ?? [])
            .filter((book) => typeof book.name === 'string' && book.name !== '')
            .map((book) => [book.code, book.name as string]),
    );
    const bookLabel = (code: string): string =>
        bookNameByCode.get(code) ?? fallbackBookLabel(code, locale);

    const runsQuery = useConsolidationRuns(canView);
    const allRuns = (runsQuery.data ?? []) as RunWithBookCode[];
    const runs = allRuns.filter(
        (item) => (item.book_code ?? 'STATUTORY') === bookCode,
    );
    const activeUlid = selectedUlid ?? runs[0]?.ulid ?? null;
    const runQuery = useConsolidationRun(activeUlid, canView);
    const run = runQuery.data;
    // Deep-link `?run=` di luar halaman pertama daftar tetap tampil di dropdown.
    const activeRun = runs.find((item) => item.ulid === activeUlid) ?? run;
    const activeRunBookCode =
        (activeRun as { book_code?: string } | undefined)?.book_code ??
        'STATUTORY';
    const actions = useConsolidationActions(activeUlid);

    const { exporting, exportData } = useExport({
        endpoint: activeUlid
            ? `/api/consolidation-runs/${activeUlid}/export`
            : '',
        method: 'get',
    });

    const isLocked = run?.status === 'locked';
    const canManage = canRun && !isLocked;
    const manualEliminations = (run?.eliminations ?? []).filter(
        (elimination) => !elimination.is_automatic,
    );
    const busy =
        actions.addElimination.isPending ||
        actions.removeElimination.isPending ||
        actions.lockRun.isPending ||
        actions.recomputeRun.isPending;

    const selectRun = (ulid: string) => setSearchParams({ run: ulid });

    const handleCreate = async (
        payload: Parameters<typeof actions.createRun.mutateAsync>[0],
    ) => {
        const payloadWithBookCode = { ...payload, book_code: bookCode };
        const result = await actions.createRun.mutateAsync(payloadWithBookCode);

        if (result.data) {
            selectRun(result.data.ulid);
        }

        return result;
    };

    const title = t('menu.consolidated_reports');
    const breadcrumbs = [
        { title: t('reports.breadcrumbGroup'), href: '#' },
        { title, href: '/reports/consolidation' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <div className="flex w-full min-w-0 flex-col gap-4 p-4">
                <PageHeader
                    className="md:gap-6"
                    actionsClassName="sm:shrink-0"
                    title={title}
                    description={p('description')}
                    actions={
                        canCreateRun && (
                            <Button
                                size="sm"
                                className="shrink-0 whitespace-nowrap"
                                onClick={() => setRunDialogOpen(true)}
                            >
                                <Plus className="mr-2 h-4 w-4" />
                                {p('new_run')}
                            </Button>
                        )
                    }
                />

                {canView && (
                    <ConsolidationRunSelector
                        runs={runs}
                        activeRun={activeRun}
                        activeUlid={activeUlid}
                        onSelect={selectRun}
                    >
                        {run && (
                            <div className="flex min-w-0 flex-col gap-2 md:w-3/5 md:flex-none md:flex-row md:flex-wrap md:items-end md:gap-2">
                                <div className="flex min-w-0 shrink-0 flex-col gap-1">
                                    <div className="flex flex-wrap items-center gap-1.5 md:min-h-8">
                                        <span className="text-xs font-medium text-muted-foreground">
                                            {p('book_code')}
                                        </span>
                                        <Badge
                                            variant="outline"
                                            className="shrink-0"
                                            data-testid="consolidation-run-book-code"
                                        >
                                            {bookLabel(activeRunBookCode)}
                                        </Badge>
                                    </div>
                                    <Select
                                        value={bookCode}
                                        onValueChange={setBookCode}
                                    >
                                        <SelectTrigger
                                            aria-label={p('book_code')}
                                            data-testid="consolidation-book-code-filter"
                                            className="w-full whitespace-nowrap md:w-auto md:min-w-[220px]"
                                        >
                                            <SelectValue
                                                placeholder={p(
                                                    'book_code_placeholder',
                                                )}
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {bookCodeOptions.map((code) => (
                                                <SelectItem
                                                    key={code}
                                                    value={code}
                                                >
                                                    {bookLabel(code)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="min-w-0 md:min-w-[340px] md:flex-1">
                                    <ConsolidationRunToolbar
                                        run={run}
                                        canManage={canManage}
                                        busy={busy}
                                        exporting={exporting}
                                        onManualEliminations={() =>
                                            setEliminationDialogOpen(true)
                                        }
                                        onRecompute={() =>
                                            actions.recomputeRun.mutate()
                                        }
                                        onLock={() => setLockConfirmOpen(true)}
                                        onExport={(format) =>
                                            exportData({ format, statement })
                                        }
                                    />
                                </div>
                            </div>
                        )}
                    </ConsolidationRunSelector>
                )}

                <ConsolidationStatusBanners
                    canView={canView}
                    activeUlid={activeUlid}
                    runsQuery={runsQuery}
                    runQuery={runQuery}
                    runCount={runs.length}
                />

                {run && (
                    <ConsolidationWorkspaceContent
                        run={run}
                        statement={statement}
                        onStatementChange={setStatement}
                    />
                )}
            </div>

            {canCreateRun && (
                <ConsolidationRunDialog
                    open={runDialogOpen}
                    onOpenChange={setRunDialogOpen}
                    loading={actions.createRun.isPending}
                    onSubmit={handleCreate}
                />
            )}
            <ConsolidationLockDialog
                open={lockConfirmOpen}
                onOpenChange={setLockConfirmOpen}
                onConfirm={() => actions.lockRun.mutate()}
            />
            <ConsolidationEliminationDialog
                open={eliminationDialogOpen && !isLocked}
                onOpenChange={setEliminationDialogOpen}
                canManage={canManage}
                loading={busy}
                manualEliminations={manualEliminations}
                onSubmit={actions.addElimination.mutateAsync}
                onRemove={(ulid) => actions.removeElimination.mutate(ulid)}
            />
        </AppLayout>
    );
}
