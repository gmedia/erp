'use client';

import { AssetDepreciationRunsMobileCardList } from '@/components/asset-depreciation-runs/AssetDepreciationRunsMobileCardList';
import { CalculateFormModal } from '@/components/asset-depreciation-runs/CalculateFormModal';
import { RunLinesModal } from '@/components/asset-depreciation-runs/RunLinesModal';
import { GenericActions } from '@/components/common/ActionsDropdown';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import {
    buildStandalonePaginationView,
    StandaloneTablePage,
    TableEmptyStateRow,
    TableLoadingRow,
} from '@/components/common/StandaloneTablePage';
import {
    type StatusActionConfig,
    StatusActionDialog,
} from '@/components/common/StatusActionDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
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
import { useAssetDepreciationRuns } from '@/hooks/useAssetDepreciationRuns';
import { usePermissions } from '@/hooks/usePermissions';
import { statusBadgeVariant } from '@/lib/status-badge';
import { BreadcrumbItem } from '@/types';
import { AssetDepreciationRun } from '@/types/asset-depreciation-run';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { type AssetDepreciationCalculationFormData } from '@/utils/schemas';
import { Ban, Calculator, CheckCircle2, Loader2, Plus } from 'lucide-react';
import { useState } from 'react';

export default function Index() {
    const { t } = useTranslation();
    const tx = (key: string, fallback: string): string => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };
    const px = (key: string, fallback: string) =>
        tx(`page.asset_depreciation_runs.${key}`, fallback);

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: px('breadcrumb_dashboard', 'Dashboard'),
            href: '/dashboard',
        },
        {
            title: px('breadcrumb_asset_management', 'Asset Management'),
            href: '/assets',
        },
        {
            title: px('breadcrumb_depreciation_runs', 'Depreciation Runs'),
            titleKey: 'menu.asset_depreciation_run',
            href: '/asset-depreciation-runs',
        },
    ];
    const {
        data,
        meta,
        isLoading,
        isCalculating,
        isPosting,
        isVoiding,
        setPage,
        setPerPage,
        calculateDepreciation,
        postToJournal,
        voidRun,
    } = useAssetDepreciationRuns();

    const [isCalcOpen, setIsCalcOpen] = useState(false);
    const [viewRunId, setViewRunId] = useState<string | null>(null);
    const [voidTarget, setVoidTarget] = useState<AssetDepreciationRun | null>(
        null,
    );

    const voidConfig: StatusActionConfig<'void'> | undefined = voidTarget
        ? {
              action: 'void',
              label: px('void_action', 'Void'),
              title: px('void_title', 'Void depreciation run?'),
              description: px(
                  'void_description',
                  'The run is cancelled and does not count toward depreciation. ' +
                      'You can calculate the same period again.',
              ),
              confirmLabel: px('void_confirm', 'Void run'),
          }
        : undefined;

    const { can } = usePermissions();
    const canEdit = can('asset_depreciation_run.edit');
    const isMobile = useIsMobile();

    const paginationView = buildStandalonePaginationView(meta, data.length);

    const renderRunActions = (item: AssetDepreciationRun) => (
        <GenericActions
            item={item}
            onView={() => setViewRunId(item.ulid)}
            extraItems={
                item.status === 'calculated' && canEdit
                    ? [
                          <DropdownMenuItem
                              key="post"
                              disabled={isPosting === item.ulid}
                              onClick={() => postToJournal(item.ulid)}
                          >
                              {isPosting === item.ulid ? (
                                  <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                              ) : (
                                  <CheckCircle2 className="mr-2 h-4 w-4 text-success" />
                              )}
                              {px('post_action', 'Post')}
                          </DropdownMenuItem>,
                          <DropdownMenuItem
                              key="void"
                              disabled={isVoiding === item.ulid}
                              onClick={() => setVoidTarget(item)}
                          >
                              {isVoiding === item.ulid ? (
                                  <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                              ) : (
                                  <Ban className="mr-2 h-4 w-4 text-destructive" />
                              )}
                              {px('void_action', 'Void')}
                          </DropdownMenuItem>,
                      ]
                    : undefined
            }
        />
    );

    const mobileEmptyState = (
        <div className="flex flex-col items-center gap-2 opacity-70">
            <Calculator className="h-10 w-10 text-muted-foreground" />
            <p className="text-lg font-medium">
                {px('no_runs_title', 'No runs found')}
            </p>
            <p className="text-sm text-muted-foreground">
                {px(
                    'no_runs_description',
                    'Start by running a new calculation.',
                )}
            </p>
            {canEdit ? (
                <Button
                    variant="outline"
                    className="mt-2"
                    onClick={() => setIsCalcOpen(true)}
                >
                    <Plus className="mr-2 h-4 w-4" />{' '}
                    {px('calculate_now', 'Calculate Now')}
                </Button>
            ) : null}
        </div>
    );

    let tableBodyContent: React.ReactNode;
    if (isLoading) {
        tableBodyContent = (
            <TableLoadingRow
                colSpan={7}
                icon={<Loader2 className="h-8 w-8 animate-spin text-primary" />}
                message={px('loading_runs', 'Loading runs...')}
            />
        );
    } else if (data.length === 0) {
        tableBodyContent = (
            <TableEmptyStateRow
                colSpan={7}
                icon={
                    <Calculator className="h-10 w-10 text-muted-foreground" />
                }
                title={px('no_runs_title', 'No runs found')}
                description={px(
                    'no_runs_description',
                    'Start by running a new calculation.',
                )}
                action={
                    canEdit ? (
                        <Button
                            variant="outline"
                            className="mt-4"
                            onClick={() => setIsCalcOpen(true)}
                        >
                            <Plus className="mr-2 h-4 w-4" />{' '}
                            {px('calculate_now', 'Calculate Now')}
                        </Button>
                    ) : undefined
                }
            />
        );
    } else {
        tableBodyContent = data.map((item) => (
            <TableRow key={item.id} className="hover:bg-muted/50">
                <TableCell className="font-medium">
                    {item.fiscal_year?.name || '-'}
                </TableCell>
                <TableCell>
                    <div className="flex flex-col gap-1">
                        <span className="text-sm">
                            {formatDateByRegionalSettings(item.period_start)}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {px('period_to', 'to')}{' '}
                            {formatDateByRegionalSettings(item.period_end)}
                        </span>
                    </div>
                </TableCell>
                <TableCell>
                    <Badge variant="outline">
                        {tx(
                            'page.asset_depreciation_runs.lines_count',
                            '{count} Assets',
                        ).replace('{count}', String(item.lines_count || 0))}
                    </Badge>
                </TableCell>
                <TableCell className="whitespace-nowrap">
                    <Badge
                        variant={statusBadgeVariant(item.status)}
                        className="capitalize"
                    >
                        {tx(
                            `page.asset_depreciation_runs.status_${item.status}`,
                            item.status,
                        )}
                    </Badge>
                </TableCell>
                <TableCell>
                    {item.journal_entry ? (
                        <span className="font-mono text-sm">
                            {item.journal_entry.entry_number}
                        </span>
                    ) : (
                        '-'
                    )}
                </TableCell>
                <TableCell>
                    <span className="text-sm">
                        {item.created_by_user?.name || '-'}
                    </span>
                </TableCell>
                <TableCell className="w-[60px] bg-background text-right md:sticky md:right-0 md:z-20">
                    <div className="flex justify-end">
                        {renderRunActions(item)}
                    </div>
                </TableCell>
            </TableRow>
        ));
    }

    const handleCalculateSubmit = async (
        formData: AssetDepreciationCalculationFormData,
    ): Promise<{ success: boolean; errors?: Record<string, string[]> }> => {
        const result = await calculateDepreciation({
            ...formData,
            fiscal_year_id: Number.parseInt(formData.fiscal_year_id, 10),
        });

        if (result === true) {
            setIsCalcOpen(false);
            return { success: true };
        }

        if (typeof result === 'object' && result.errors) {
            return { success: false, errors: result.errors };
        }

        return { success: false };
    };

    return (
        <StandaloneTablePage
            title={t('page.asset_depreciation_runs.title')}
            heading={t('menu.asset_depreciation_run')}
            breadcrumbs={breadcrumbs}
            description={t('page.asset_depreciation_runs.description')}
            actions={
                canEdit ? (
                    <Button onClick={() => setIsCalcOpen(true)}>
                        <Calculator className="mr-2 h-4 w-4" />
                        {px('run_calculation', 'Run Calculation')}
                    </Button>
                ) : undefined
            }
        >
            {isMobile ? (
                <AssetDepreciationRunsMobileCardList
                    rows={data}
                    isLoading={isLoading}
                    renderActions={renderRunActions}
                    emptyState={mobileEmptyState}
                />
            ) : (
                <Table>
                    <TableHeader className="[&_th]:text-muted-foreground">
                        <TableRow>
                            <TableHead>
                                {px('col_fiscal_year', 'Fiscal Year')}
                            </TableHead>
                            <TableHead>{px('col_period', 'Period')}</TableHead>
                            <TableHead>{px('col_lines', 'Lines')}</TableHead>
                            <TableHead className="whitespace-nowrap">
                                {px('col_status', 'Status')}
                            </TableHead>
                            <TableHead>
                                {px('col_journal', 'Journal')}
                            </TableHead>
                            <TableHead>
                                {px('col_created_by', 'Created By')}
                            </TableHead>
                            <TableHead className="w-[60px] bg-background text-right md:sticky md:right-0 md:z-20">
                                <span className="sr-only">
                                    {px('actions_label', 'Actions')}
                                </span>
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

            <CalculateFormModal
                open={isCalcOpen}
                loading={isCalculating}
                onClose={() => setIsCalcOpen(false)}
                onSubmit={handleCalculateSubmit}
            />

            <RunLinesModal
                runId={viewRunId}
                open={viewRunId !== null}
                onClose={() => setViewRunId(null)}
            />

            <StatusActionDialog
                config={voidConfig}
                processing={isVoiding !== null}
                processingLabel={px('voiding', 'Voiding...')}
                onConfirm={async () => {
                    if (!voidTarget) return;
                    const ok = await voidRun(voidTarget.ulid);
                    if (ok) setVoidTarget(null);
                }}
                onCancel={() => setVoidTarget(null)}
            />
        </StandaloneTablePage>
    );
}
