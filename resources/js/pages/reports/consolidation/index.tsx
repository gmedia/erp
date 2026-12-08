import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { ConsolidationEliminationDialog } from '@/components/consolidation/ConsolidationEliminationDialog';
import { ConsolidationLockDialog } from '@/components/consolidation/ConsolidationLockDialog';
import { ConsolidationRunDialog } from '@/components/consolidation/ConsolidationRunDialog';
import { ConsolidationRunSelector } from '@/components/consolidation/ConsolidationRunSelector';
import { ConsolidationRunToolbar } from '@/components/consolidation/ConsolidationRunToolbar';
import { ConsolidationWorkspaceContent } from '@/components/consolidation/ConsolidationWorkspaceContent';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useConsolidationActions,
    useConsolidationRun,
    useConsolidationRuns,
} from '@/hooks/useConsolidationRuns';
import { useExport } from '@/hooks/useExport';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import type { ConsolidationStatementKey } from '@/types/consolidation';
import { Layers, Plus } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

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

                {canView && (
                    <ConsolidationRunSelector
                        runs={runs}
                        activeRun={activeRun}
                        activeUlid={activeUlid}
                        onSelect={selectRun}
                    >
                        {run && (
                            <ConsolidationRunToolbar
                                run={run}
                                canManage={canRun && !isLocked}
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
                        )}
                    </ConsolidationRunSelector>
                )}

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

                {run && (
                    <ConsolidationWorkspaceContent
                        run={run}
                        statement={statement}
                        onStatementChange={setStatement}
                    />
                )}
            </div>

            {canCreateRun ? (
                <ConsolidationRunDialog
                    open={runDialogOpen}
                    onOpenChange={setRunDialogOpen}
                    loading={actions.createRun.isPending}
                    onSubmit={handleCreate}
                />
            ) : null}
            <ConsolidationLockDialog
                open={lockConfirmOpen}
                onOpenChange={setLockConfirmOpen}
                onConfirm={() => actions.lockRun.mutate()}
            />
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
