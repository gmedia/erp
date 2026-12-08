import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { ConsolidationEliminationDialog } from '@/components/consolidation/ConsolidationEliminationDialog';
import { ConsolidationEquityBreakdown } from '@/components/consolidation/ConsolidationEquityBreakdown';
import { ConsolidationRateSnapshots } from '@/components/consolidation/ConsolidationRateSnapshots';
import { ConsolidationRunDialog } from '@/components/consolidation/ConsolidationRunDialog';
import { ConsolidationStatementTable } from '@/components/consolidation/ConsolidationStatementTable';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useConsolidationActions,
    useConsolidationRun,
    useConsolidationRuns,
} from '@/hooks/useConsolidationRuns';
import { useExport } from '@/hooks/useExport';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { statusBadgeVariant } from '@/lib/status-badge';
import type {
    ConsolidationRunSummary,
    ConsolidationStatementKey,
} from '@/types/consolidation';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import {
    Download,
    FileText,
    Layers,
    Loader2,
    Lock,
    Plus,
    RefreshCw,
    Scale,
} from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

const STATEMENTS: ConsolidationStatementKey[] = [
    'trial_balance',
    'income_statement',
    'balance_sheet',
];

const runLabel = (run: ConsolidationRunSummary): string =>
    `${run.run_number} · ${run.parent_company.code} · ${run.fiscal_year.name} · ${formatDateByRegionalSettings(run.as_of_date)} · ${run.reporting_currency.code}`;

export default function ConsolidationReportPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [searchParams, setSearchParams] = useSearchParams();
    const selectedUlid = searchParams.get('run');
    const [statement, setStatement] =
        useState<ConsolidationStatementKey>('trial_balance');
    const [runDialogOpen, setRunDialogOpen] = useState(false);
    const [eliminationDialogOpen, setEliminationDialogOpen] = useState(false);
    const [lockConfirmOpen, setLockConfirmOpen] = useState(false);

    const p = (key: string) => t(`page.consolidation_reports.${key}`);
    // Backend: seluruh rute butuh `view_all_companies` + `consolidation_report`; aksi tulis butuh
    // `consolidation_report.run`. Tanpa izin, tidak ada query yang dijalankan (tanpa 403 / toast).
    const canView = can('view_all_companies') && can('consolidation_report');
    const canRun = canView && can('consolidation_report.run');
    // Dialog Run memuat lookup perusahaan, tahun fiskal, dan mata uang: tanpa izin itu hasilnya 403 diam-diam.
    const canCreateRun =
        canRun && can('company') && can('fiscal_year') && can('currency');

    const runsQuery = useConsolidationRuns(canView);
    const runs = runsQuery.data ?? [];
    const activeUlid = selectedUlid ?? runs[0]?.ulid ?? null;
    const runQuery = useConsolidationRun(activeUlid, canView);
    const run = runQuery.data;
    // Deep-link `?run=` di luar halaman pertama daftar tetap tampil di dropdown.
    const activeRun = runs.find((item) => item.ulid === activeUlid) ?? run;
    const actions = useConsolidationActions(activeUlid);

    const { exporting, exportData } = useExport({
        endpoint: activeUlid
            ? `/api/consolidation-runs/${activeUlid}/export`
            : '',
        method: 'get',
    });

    const isLocked = run?.status === 'locked';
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
        const result = await actions.createRun.mutateAsync(payload);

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
                    title={title}
                    description={p('description')}
                    actions={
                        canCreateRun ? (
                            <Button
                                size="sm"
                                onClick={() => setRunDialogOpen(true)}
                            >
                                <Plus className="mr-2 h-4 w-4" />
                                {p('new_run')}
                            </Button>
                        ) : null
                    }
                />

                {canView ? null : (
                    <div data-testid="consolidation-forbidden">
                        <PageBanner
                            tone="destructive"
                            title={p('forbidden_title')}
                        >
                            {p('forbidden_description')}
                        </PageBanner>
                    </div>
                )}

                {canView ? (
                    <Card data-testid="consolidation-run-selector">
                        <CardContent className="flex flex-col gap-3 pt-4 md:flex-row md:items-end">
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <span className="text-xs font-medium text-muted-foreground">
                                    {p('select_run')}
                                </span>
                                <Select
                                    value={activeUlid ?? ''}
                                    onValueChange={selectRun}
                                    disabled={runs.length === 0}
                                >
                                    <SelectTrigger
                                        aria-label={p('select_run')}
                                        className="w-full"
                                    >
                                        <SelectValue
                                            placeholder={p(
                                                'select_run_placeholder',
                                            )}
                                        >
                                            {activeRun ? (
                                                <span
                                                    className="block min-w-0 truncate text-left"
                                                    title={runLabel(activeRun)}
                                                >
                                                    {runLabel(activeRun)}
                                                </span>
                                            ) : null}
                                        </SelectValue>
                                    </SelectTrigger>
                                    <SelectContent>
                                        {runs.map((item) => (
                                            <SelectItem
                                                key={item.ulid}
                                                value={item.ulid}
                                            >
                                                {runLabel(item)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            {run ? (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge
                                        variant={statusBadgeVariant(run.status)}
                                        data-testid="consolidation-run-status"
                                    >
                                        {t(`status.${run.status}`)}
                                    </Badge>
                                    {canRun && !isLocked ? (
                                        <>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={busy}
                                                onClick={() =>
                                                    setEliminationDialogOpen(
                                                        true,
                                                    )
                                                }
                                            >
                                                <Scale className="mr-2 h-4 w-4" />
                                                {p('manual_eliminations')}
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={busy}
                                                onClick={() =>
                                                    actions.recomputeRun.mutate()
                                                }
                                            >
                                                <RefreshCw className="mr-2 h-4 w-4" />
                                                {p('recompute_run')}
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={busy}
                                                onClick={() =>
                                                    setLockConfirmOpen(true)
                                                }
                                            >
                                                <Lock className="mr-2 h-4 w-4" />
                                                {p('lock_run')}
                                            </Button>
                                        </>
                                    ) : null}
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={exporting}
                                        onClick={() =>
                                            exportData({
                                                format: 'xlsx',
                                                statement,
                                            })
                                        }
                                    >
                                        {exporting ? (
                                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                        ) : (
                                            <Download className="mr-2 h-4 w-4" />
                                        )}
                                        {p('export_excel')}
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={exporting}
                                        onClick={() =>
                                            exportData({
                                                format: 'pdf',
                                                statement,
                                            })
                                        }
                                    >
                                        <FileText className="mr-2 h-4 w-4" />
                                        {p('export_pdf')}
                                    </Button>
                                </div>
                            ) : null}
                        </CardContent>
                    </Card>
                ) : null}

                {runsQuery.isLoading || (activeUlid && runQuery.isLoading) ? (
                    <div className="flex items-center justify-center p-8 text-muted-foreground">
                        {t('reports.financial.loading')}
                    </div>
                ) : null}

                {canView && (runsQuery.isError || runQuery.isError) ? (
                    <PageBanner tone="destructive" title={p('load_error')} />
                ) : null}

                {canView &&
                !runsQuery.isLoading &&
                !runsQuery.isError &&
                !runQuery.isError &&
                runs.length === 0 ? (
                    <div data-testid="consolidation-empty">
                        <PageBanner
                            tone="info"
                            icon={Layers}
                            title={p('empty_title')}
                        >
                            {p('empty_description')}
                        </PageBanner>
                    </div>
                ) : null}

                {run ? (
                    <>
                        {isLocked ? (
                            <PageBanner
                                tone="warning"
                                title={p('locked_notice')}
                            />
                        ) : null}

                        <ConsolidationRateSnapshots
                            snapshots={run.rate_snapshots}
                        />

                        <ConsolidationEquityBreakdown report={run.report} />

                        <Tabs
                            value={statement}
                            onValueChange={(value) =>
                                setStatement(value as ConsolidationStatementKey)
                            }
                        >
                            <TabsList>
                                {STATEMENTS.map((key) => (
                                    <TabsTrigger key={key} value={key}>
                                        {p(`tab_${key}`)}
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                            {STATEMENTS.map((key) => (
                                <TabsContent
                                    key={key}
                                    value={key}
                                    className="min-w-0"
                                >
                                    <ConsolidationStatementTable
                                        report={run.report}
                                        statement={key}
                                    />
                                </TabsContent>
                            ))}
                        </Tabs>
                    </>
                ) : null}
            </div>

            {canCreateRun ? (
                <ConsolidationRunDialog
                    open={runDialogOpen}
                    onOpenChange={setRunDialogOpen}
                    loading={actions.createRun.isPending}
                    onSubmit={handleCreate}
                />
            ) : null}
            <AlertDialog
                open={lockConfirmOpen}
                onOpenChange={setLockConfirmOpen}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {p('lock_confirm_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {p('lock_confirm_description')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => actions.lockRun.mutate()}
                        >
                            {p('lock_confirm_action')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
            <ConsolidationEliminationDialog
                open={eliminationDialogOpen && !isLocked}
                onOpenChange={setEliminationDialogOpen}
                canManage={canRun && !isLocked}
                loading={busy}
                manualEliminations={manualEliminations}
                onSubmit={actions.addElimination.mutateAsync}
                onRemove={(ulid) => actions.removeElimination.mutate(ulid)}
            />
        </AppLayout>
    );
}
