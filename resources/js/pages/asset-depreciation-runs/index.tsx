'use client';

import { createAssetDepreciationRunColumns } from '@/components/asset-depreciation-runs/AssetDepreciationRunColumns';
import { CalculateFormModal } from '@/components/asset-depreciation-runs/CalculateFormModal';
import { RunLinesModal } from '@/components/asset-depreciation-runs/RunLinesModal';
import { DataTable } from '@/components/common/DataTableCore';
import {
    createAsyncSelectFilterField,
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import {
    buildStandalonePaginationView,
    StandaloneTablePage,
} from '@/components/common/StandaloneTablePage';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { useAssetDepreciationRuns } from '@/hooks/useAssetDepreciationRuns';
import { usePermissions } from '@/hooks/usePermissions';
import { BreadcrumbItem } from '@/types';
import { AssetDepreciationRun } from '@/types/asset-depreciation-run';
import { type AssetDepreciationCalculationFormData } from '@/utils/schemas';
import { Ban, Calculator, CheckCircle2, Loader2, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';

const noop = () => undefined;
const FILTER_FIELDS: FieldDescriptor[] = [
    createAsyncSelectFilterField(
        'fiscal_year_id',
        {
            key: 'page.asset_depreciation_runs.col_fiscal_year',
            fallback: 'Fiscal Year',
        },
        '/api/fiscal-years',
        {
            key: 'page.asset_depreciation_runs.col_fiscal_year',
            fallback: 'Fiscal Year',
        },
    ),
    createSelectFilterField(
        'status',
        { key: 'page.asset_depreciation_runs.col_status', fallback: 'Status' },
        translatedOptions('page.asset_depreciation_runs.status_', [
            ['calculated', 'Calculated'],
            ['posted', 'Posted'],
            ['void', 'Void'],
        ]),
        { key: 'filter.select_status', fallback: 'Select status' },
    ),
];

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
        filters,
        applyFilters,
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
    const columns = useMemo(() => createAssetDepreciationRunColumns(t), [t]);

    const paginationView = buildStandalonePaginationView(meta, data.length);

    const runActions = (item: AssetDepreciationRun) =>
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
            : [];

    const emptyState = (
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
        >
            <DataTable<AssetDepreciationRun>
                columns={columns}
                data={data}
                pagination={paginationView}
                onPageChange={setPage}
                onPageSizeChange={setPerPage}
                onSearchChange={noop}
                hideSearch
                filters={filters}
                filterFields={FILTER_FIELDS}
                onFilterChange={applyFilters}
                onResetFilters={() => applyFilters({})}
                extraToolbarActions={
                    canEdit ? (
                        <Button
                            size="sm"
                            className="max-md:h-11"
                            onClick={() => setIsCalcOpen(true)}
                        >
                            <Calculator className="h-4 w-4" />
                            {px('run_calculation', 'Run Calculation')}
                        </Button>
                    ) : undefined
                }
                isLoading={isLoading}
                emptyState={emptyState}
                onView={(item) => setViewRunId(item.ulid)}
                getExtraActionItems={runActions}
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
