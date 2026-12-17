'use client';

import { useListTable } from '@/components/common/list-table';
import {
    manufacturingActiveColumn,
    manufacturingIdentityColumn,
    manufacturingNameColumn,
    manufacturingNumericColumn,
} from '@/components/manufacturing/manufacturing-columns';
import {
    ManufacturingActiveFilter,
    ManufacturingErrorAlert,
    ManufacturingSelectFilter,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { ManufacturingCrudDataTable } from '@/components/manufacturing/ManufacturingCrudDataTable';
import { ManufacturingCrudDialogs } from '@/components/manufacturing/ManufacturingCrudDialogs';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingPageShell } from '@/components/manufacturing/ManufacturingPageShell';
import { QcInspectionFormDialog } from '@/components/manufacturing/QcInspectionFormDialog';
import { QcPlanFormDialog } from '@/components/manufacturing/QcPlanFormDialog';
import { QcRecordResultsDialog } from '@/components/manufacturing/QcRecordResultsDialog';
import { useManufacturingCrudPage } from '@/components/manufacturing/useManufacturingCrudPage';
import { useManufacturingList } from '@/components/manufacturing/useManufacturingList';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type {
    QcInspection,
    QcInspectionPlan,
} from '@/types/manufacturing-advanced';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatDateTime, formatPercent } from '@/utils/formatters';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { toast } from 'sonner';

const QC_STAGES = ['incoming', 'in_process', 'final'] as const;
const QC_STATUSES = [
    'draft',
    'in_progress',
    'passed',
    'failed',
    'conditional',
] as const;

function stageLabelKey(stage: string): string {
    return `page.qc_inspections.stage_${stage}`;
}

export default function QcInspectionsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const plansTable = useListTable(15);
    const inspectionsTable = useListTable(15);

    const [tab, setTab] = useState<'plans' | 'inspections'>('plans');
    const [planStage, setPlanStage] = useState('');
    const [planActive, setPlanActive] = useState('');
    const [inspectionStatus, setInspectionStatus] = useState('');
    const [inspectionSource, setInspectionSource] = useState('');

    const plans = useManufacturingCrudPage<QcInspectionPlan>({
        resource: 'qc-inspection-plans',
        queryKey: ['qc-inspection-plans'],
        table: plansTable,
        filters: { stage: planStage, is_active: planActive },
        savedMessage: t('page.qc_inspections.plan_saved'),
        deletedMessage: t('page.qc_inspections.plan_deleted'),
    });
    const {
        setDeleting: setDeletingPlan,
        openCreate: openCreatePlan,
        openEdit: openEditPlan,
    } = plans;

    const [inspectionDialogOpen, setInspectionDialogOpen] = useState(false);
    const [recording, setRecording] = useState<QcInspection | null>(null);

    const inspectionsQuery = useManufacturingList<QcInspection>({
        resource: 'qc-inspections',
        table: inspectionsTable,
        filters: {
            status: inspectionStatus,
            source_type: inspectionSource,
        },
    });

    const invalidateInspections = () => {
        void queryClient.invalidateQueries({ queryKey: ['qc-inspections'] });
    };

    const createInspectionMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            await axios.post('/api/qc-inspections', payload);
        },
        onSuccess: () => {
            toast.success(t('page.qc_inspections.inspection_saved'));
            setInspectionDialogOpen(false);
            invalidateInspections();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const recordMutation = useMutation({
        mutationFn: async ({
            inspection,
            payload,
        }: {
            inspection: QcInspection;
            payload: Record<string, unknown>;
        }) => {
            await axios.post(
                `/api/qc-inspections/${inspection.ulid}/record`,
                payload,
            );
        },
        onSuccess: () => {
            toast.success(t('page.qc_inspections.record_saved'));
            setRecording(null);
            invalidateInspections();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const planColumns = useMemo<ColumnDef<QcInspectionPlan>[]>(
        () => [
            manufacturingIdentityColumn<QcInspectionPlan>(
                'code',
                t('page.qc_inspections.plan_code'),
            ),
            manufacturingNameColumn<QcInspectionPlan>(
                t('page.qc_inspections.plan_name'),
            ),
            {
                id: 'stage',
                header: t('page.qc_inspections.stage'),
                meta: {
                    headerLabel: t('page.qc_inspections.stage'),
                    mobile: 'badge',
                    mobileLabel: t('page.qc_inspections.stage'),
                },
                cell: ({ row }) => (
                    <Badge variant="secondary">
                        {t(stageLabelKey(row.original.stage))}
                    </Badge>
                ),
            },
            {
                id: 'product',
                header: t('page.qc_inspections.product'),
                meta: {
                    headerLabel: t('page.qc_inspections.product'),
                    mobile: 'detail',
                    mobileLabel: t('page.qc_inspections.product'),
                },
                cell: ({ row }) => (
                    <div className="max-w-56 truncate">
                        {row.original.product
                            ? `${row.original.product.code} — ${row.original.product.name}`
                            : (row.original.product_category?.name ??
                              t('page.qc_inspections.any_product'))}
                    </div>
                ),
            },
            manufacturingNumericColumn<QcInspectionPlan>(
                'criteria_count',
                t('page.qc_inspections.criteria'),
                (plan) => plan.criteria.length,
            ),
            manufacturingActiveColumn<QcInspectionPlan>(
                t('page.qc_inspections.is_active'),
            ),
            createActionsColumn<QcInspectionPlan>({
                onEdit: openEditPlan,
                onDelete: (plan) => setDeletingPlan(plan),
                canEdit: () => can('qc_inspection.edit'),
                canDelete: () => can('qc_inspection.delete'),
            }),
        ],
        [can, openEditPlan, setDeletingPlan, t],
    );

    const inspectionColumns = useMemo<ColumnDef<QcInspection>[]>(
        () => [
            manufacturingIdentityColumn<QcInspection>(
                'inspection_number',
                t('page.qc_inspections.inspection_number'),
            ),
            {
                id: 'product',
                header: t('page.qc_inspections.product'),
                meta: {
                    headerLabel: t('page.qc_inspections.product'),
                    mobile: 'detail',
                    mobileLabel: t('page.qc_inspections.product'),
                },
                cell: ({ row }) => (
                    <div className="max-w-56 truncate">
                        {row.original.product
                            ? `${row.original.product.code} — ${row.original.product.name}`
                            : '—'}
                    </div>
                ),
            },
            {
                id: 'plan',
                header: t('page.qc_inspections.plan'),
                meta: {
                    headerLabel: t('page.qc_inspections.plan'),
                    mobile: 'detail',
                    mobileLabel: t('page.qc_inspections.plan'),
                },
                cell: ({ row }) => (
                    <div className="max-w-48 truncate">
                        {row.original.plan
                            ? `${row.original.plan.code} — ${row.original.plan.name}`
                            : '—'}
                    </div>
                ),
            },
            {
                id: 'source',
                header: t('page.qc_inspections.source'),
                meta: {
                    headerLabel: t('page.qc_inspections.source'),
                    mobile: 'detail',
                    mobileLabel: t('page.qc_inspections.source'),
                },
                cell: ({ row }) => (
                    <div className="text-xs">
                        <div>
                            {t(
                                `page.qc_inspections.source_${row.original.source_type}`,
                            )}
                        </div>
                        <div className="text-muted-foreground">
                            #{row.original.source_id}
                        </div>
                    </div>
                ),
            },
            {
                id: 'status',
                header: t('page.qc_inspections.status'),
                meta: {
                    headerLabel: t('page.qc_inspections.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.qc_inspections.status'),
                },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge status={row.original.status} />
                ),
            },
            manufacturingNumericColumn<QcInspection>(
                'compliance_pct',
                t('page.qc_inspections.compliance'),
                (inspection) =>
                    formatPercent(inspection.compliance_pct, {
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    }),
            ),
            {
                id: 'inspected_at',
                header: t('page.qc_inspections.inspected_at'),
                meta: {
                    headerLabel: t('page.qc_inspections.inspected_at'),
                    mobile: 'detail',
                    mobileLabel: t('page.qc_inspections.inspected_at'),
                },
                cell: ({ row }) => (
                    <div className="text-xs whitespace-nowrap text-muted-foreground">
                        {formatDateTime(row.original.inspected_at, {
                            fallback: '—',
                        })}
                    </div>
                ),
            },
            {
                id: 'actions_custom',
                enableHiding: false,
                size: 56,
                meta: { headerLabel: t('common.actions') },
                cell: ({ row }) => {
                    const inspection = row.original;
                    const canRecord =
                        can('qc_inspection.edit') &&
                        (inspection.status === 'draft' ||
                            inspection.status === 'in_progress');

                    if (!canRecord) {
                        return <span className="text-muted-foreground">—</span>;
                    }

                    return (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setRecording(inspection)}
                        >
                            {t('page.qc_inspections.record_results')}
                        </Button>
                    );
                },
            },
        ],
        [can, t],
    );

    const inspectionExtraActions = (inspection: QcInspection): ReactNode[] => {
        const canRecord =
            can('qc_inspection.edit') &&
            (inspection.status === 'draft' ||
                inspection.status === 'in_progress');

        if (!canRecord) {
            return [];
        }

        return [
            <DropdownMenuItem
                key="record"
                onClick={() => setRecording(inspection)}
            >
                {t('page.qc_inspections.record_results')}
            </DropdownMenuItem>,
        ];
    };

    return (
        <ManufacturingPageShell
            title={t('page.qc_inspections.title')}
            description={t('page.qc_inspections.description')}
            actions={
                tab === 'plans' ? (
                    <Button
                        onClick={openCreatePlan}
                        disabled={!can('qc_inspection.create')}
                    >
                        <Plus className="size-3.5" />
                        {t('page.qc_inspections.add_plan')}
                    </Button>
                ) : (
                    <Button
                        onClick={() => setInspectionDialogOpen(true)}
                        disabled={!can('qc_inspection.create')}
                    >
                        <Plus className="size-3.5" />
                        {t('page.qc_inspections.add_inspection')}
                    </Button>
                )
            }
        >
            <Tabs
                value={tab}
                onValueChange={(value) =>
                    setTab(value as 'plans' | 'inspections')
                }
            >
                <TabsList>
                    <TabsTrigger value="plans">
                        {t('page.qc_inspections.tab_plans')}
                    </TabsTrigger>
                    <TabsTrigger value="inspections">
                        {t('page.qc_inspections.tab_inspections')}
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="plans" className="space-y-4">
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                        <ManufacturingSelectFilter
                            value={planStage}
                            onChange={(value) => {
                                setPlanStage(value);
                                plansTable.setPage(1);
                            }}
                            ariaLabel={t('page.qc_inspections.stage')}
                            allLabel={t('page.qc_inspections.all_stages')}
                            options={QC_STAGES.map((stage) => ({
                                value: stage,
                                label: t(stageLabelKey(stage)),
                            }))}
                        />
                        <ManufacturingActiveFilter
                            value={planActive}
                            onChange={(value) => {
                                setPlanActive(value);
                                plansTable.setPage(1);
                            }}
                            ariaLabel={t('page.qc_inspections.is_active')}
                        />
                    </div>

                    <ManufacturingCrudDataTable<QcInspectionPlan>
                        crud={plans}
                        columns={planColumns}
                        entityName={t('page.qc_inspections.tab_plans')}
                        errorTitle={t('page.qc_inspections.plans_load_error')}
                        searchPlaceholder={t(
                            'page.qc_inspections.plan_search_placeholder',
                        )}
                        permissionPrefix="qc_inspection"
                        hideAdd
                        onResetFilters={() => {
                            plansTable.resetSearch();
                            setPlanStage('');
                            setPlanActive('');
                        }}
                    />
                </TabsContent>

                <TabsContent value="inspections" className="space-y-4">
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                        <ManufacturingSelectFilter
                            value={inspectionStatus}
                            onChange={(value) => {
                                setInspectionStatus(value);
                                inspectionsTable.setPage(1);
                            }}
                            ariaLabel={t('page.qc_inspections.status')}
                            allLabel={t('page.qc_inspections.all_statuses')}
                            options={QC_STATUSES.map((status) => ({
                                value: status,
                                label: t(
                                    `page.qc_inspections.status_${status}`,
                                ),
                            }))}
                        />
                        <ManufacturingSelectFilter
                            value={inspectionSource}
                            onChange={(value) => {
                                setInspectionSource(value);
                                inspectionsTable.setPage(1);
                            }}
                            ariaLabel={t('page.qc_inspections.source_type')}
                            allLabel={t('page.qc_inspections.all_sources')}
                            options={[
                                {
                                    value: 'goods_receipt',
                                    label: t(
                                        'page.qc_inspections.source_goods_receipt',
                                    ),
                                },
                                {
                                    value: 'production_order',
                                    label: t(
                                        'page.qc_inspections.source_production_order',
                                    ),
                                },
                            ]}
                        />
                    </div>

                    {inspectionsQuery.isError ? (
                        <ManufacturingErrorAlert
                            error={inspectionsQuery.error}
                            onRetry={() => void inspectionsQuery.refetch()}
                            title={t(
                                'page.qc_inspections.inspections_load_error',
                            )}
                        />
                    ) : null}

                    <ManufacturingDataTable<QcInspection>
                        columns={inspectionColumns}
                        data={inspectionsQuery.data?.data ?? []}
                        meta={inspectionsQuery.data?.meta}
                        table={inspectionsTable}
                        isLoading={inspectionsQuery.isLoading}
                        entityName={t('page.qc_inspections.tab_inspections')}
                        getExtraActionItems={inspectionExtraActions}
                        searchPlaceholder={t(
                            'page.qc_inspections.inspection_search_placeholder',
                        )}
                        onResetFilters={() => {
                            inspectionsTable.resetSearch();
                            setInspectionStatus('');
                            setInspectionSource('');
                        }}
                    />
                </TabsContent>
            </Tabs>

            <ManufacturingCrudDialogs
                crud={plans}
                deleteTitle={t('page.qc_inspections.delete_plan_title')}
                deleteDescription={(plan) =>
                    t('page.qc_inspections.delete_plan_confirm', {
                        code: plan.code,
                    })
                }
                renderForm={(props) => <QcPlanFormDialog {...props} />}
            />

            {inspectionDialogOpen ? (
                <QcInspectionFormDialog
                    isSaving={createInspectionMutation.isPending}
                    onClose={() => setInspectionDialogOpen(false)}
                    onSubmit={(payload) =>
                        createInspectionMutation.mutate(payload)
                    }
                />
            ) : null}

            {recording !== null ? (
                <QcRecordResultsDialog
                    inspection={recording}
                    isSaving={recordMutation.isPending}
                    onClose={() => setRecording(null)}
                    onSubmit={(payload) =>
                        recordMutation.mutate({
                            inspection: recording,
                            payload,
                        })
                    }
                />
            ) : null}
        </ManufacturingPageShell>
    );
}
