'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingDeleteDialog } from '@/components/manufacturing/ManufacturingDeleteDialog';
import { QcInspectionFormDialog } from '@/components/manufacturing/QcInspectionFormDialog';
import { QcPlanFormDialog } from '@/components/manufacturing/QcPlanFormDialog';
import { QcRecordResultsDialog } from '@/components/manufacturing/QcRecordResultsDialog';
import {
    ManufacturingErrorAlert,
    ManufacturingSelectFilter,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    ManufacturingPaginatedResponse,
    QcInspection,
    QcInspectionPlan,
} from '@/types/manufacturing-advanced';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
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

    const [planDialogOpen, setPlanDialogOpen] = useState(false);
    const [editingPlan, setEditingPlan] = useState<QcInspectionPlan | null>(
        null,
    );
    const [deletingPlan, setDeletingPlan] = useState<QcInspectionPlan | null>(
        null,
    );
    const [inspectionDialogOpen, setInspectionDialogOpen] = useState(false);
    const [recording, setRecording] = useState<QcInspection | null>(null);

    const plansQuery = useQuery({
        queryKey: [
            'qc-inspection-plans',
            plansTable.page,
            plansTable.perPage,
            plansTable.search,
            planStage,
            planActive,
        ],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<QcInspectionPlan>
            >('/api/qc-inspection-plans', {
                params: {
                    page: plansTable.page,
                    per_page: plansTable.perPage,
                    search:
                        plansTable.search === ''
                            ? undefined
                            : plansTable.search,
                    stage: planStage === '' ? undefined : planStage,
                    is_active: planActive === '' ? undefined : planActive,
                },
            });

            return data;
        },
    });

    const inspectionsQuery = useQuery({
        queryKey: [
            'qc-inspections',
            inspectionsTable.page,
            inspectionsTable.perPage,
            inspectionsTable.search,
            inspectionStatus,
            inspectionSource,
        ],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<QcInspection>
            >('/api/qc-inspections', {
                params: {
                    page: inspectionsTable.page,
                    per_page: inspectionsTable.perPage,
                    search:
                        inspectionsTable.search === ''
                            ? undefined
                            : inspectionsTable.search,
                    status:
                        inspectionStatus === '' ? undefined : inspectionStatus,
                    source_type:
                        inspectionSource === '' ? undefined : inspectionSource,
                },
            });

            return data;
        },
    });

    const invalidatePlans = () => {
        void queryClient.invalidateQueries({
            queryKey: ['qc-inspection-plans'],
        });
    };

    const invalidateInspections = () => {
        void queryClient.invalidateQueries({ queryKey: ['qc-inspections'] });
    };

    const savePlanMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editingPlan === null) {
                await axios.post('/api/qc-inspection-plans', payload);
            } else {
                await axios.put(
                    `/api/qc-inspection-plans/${editingPlan.ulid}`,
                    payload,
                );
            }
        },
        onSuccess: () => {
            toast.success(t('page.qc_inspections.plan_saved'));
            setPlanDialogOpen(false);
            setEditingPlan(null);
            invalidatePlans();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deletePlanMutation = useMutation({
        mutationFn: async (plan: QcInspectionPlan) => {
            await axios.delete(`/api/qc-inspection-plans/${plan.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.qc_inspections.plan_deleted'));
            setDeletingPlan(null);
            invalidatePlans();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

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
            {
                accessorKey: 'code',
                header: t('page.qc_inspections.plan_code'),
                meta: {
                    headerLabel: t('page.qc_inspections.plan_code'),
                    identity: true,
                },
                cell: ({ row }) => (
                    <div className="font-medium text-foreground">
                        {row.original.code}
                    </div>
                ),
            },
            {
                accessorKey: 'name',
                header: t('page.qc_inspections.plan_name'),
                meta: { headerLabel: t('page.qc_inspections.plan_name') },
                cell: ({ row }) => (
                    <div
                        className="max-w-56 truncate"
                        title={row.original.name}
                    >
                        {row.original.name}
                    </div>
                ),
            },
            {
                id: 'stage',
                header: t('page.qc_inspections.stage'),
                meta: { headerLabel: t('page.qc_inspections.stage') },
                cell: ({ row }) => (
                    <Badge variant="secondary">
                        {t(stageLabelKey(row.original.stage))}
                    </Badge>
                ),
            },
            {
                id: 'product',
                header: t('page.qc_inspections.product'),
                meta: { headerLabel: t('page.qc_inspections.product') },
                cell: ({ row }) => (
                    <div className="max-w-56 truncate">
                        {row.original.product
                            ? `${row.original.product.code} — ${row.original.product.name}`
                            : (row.original.product_category?.name ??
                              t('page.qc_inspections.any_product'))}
                    </div>
                ),
            },
            {
                id: 'criteria_count',
                header: t('page.qc_inspections.criteria'),
                meta: {
                    headerLabel: t('page.qc_inspections.criteria'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.criteria.length}
                    </div>
                ),
            },
            {
                id: 'is_active',
                header: t('page.qc_inspections.is_active'),
                meta: { headerLabel: t('page.qc_inspections.is_active') },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge
                        status={row.original.is_active ? 'active' : 'inactive'}
                    />
                ),
            },
            createActionsColumn<QcInspectionPlan>({
                onEdit: (plan) => {
                    setEditingPlan(plan);
                    setPlanDialogOpen(true);
                },
                onDelete: (plan) => setDeletingPlan(plan),
                canEdit: () => can('qc_inspection.edit'),
                canDelete: () => can('qc_inspection.delete'),
            }),
        ],
        [can, t],
    );

    const inspectionColumns = useMemo<ColumnDef<QcInspection>[]>(
        () => [
            {
                accessorKey: 'inspection_number',
                header: t('page.qc_inspections.inspection_number'),
                meta: {
                    headerLabel: t('page.qc_inspections.inspection_number'),
                    identity: true,
                },
                cell: ({ row }) => (
                    <div className="font-medium text-foreground">
                        {row.original.inspection_number}
                    </div>
                ),
            },
            {
                id: 'product',
                header: t('page.qc_inspections.product'),
                meta: { headerLabel: t('page.qc_inspections.product') },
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
                meta: { headerLabel: t('page.qc_inspections.plan') },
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
                meta: { headerLabel: t('page.qc_inspections.source') },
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
                meta: { headerLabel: t('page.qc_inspections.status') },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge status={row.original.status} />
                ),
            },
            {
                accessorKey: 'compliance_pct',
                header: t('page.qc_inspections.compliance'),
                meta: {
                    headerLabel: t('page.qc_inspections.compliance'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.compliance_pct}%
                    </div>
                ),
            },
            {
                id: 'inspected_at',
                header: t('page.qc_inspections.inspected_at'),
                meta: { headerLabel: t('page.qc_inspections.inspected_at') },
                cell: ({ row }) => (
                    <div className="text-xs whitespace-nowrap text-muted-foreground">
                        {row.original.inspected_at ?? '—'}
                    </div>
                ),
            },
            {
                id: 'actions',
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

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.qc_inspections.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.qc_inspections.title')}
                    description={t('page.qc_inspections.description')}
                    actions={
                        tab === 'plans' ? (
                            <Button
                                onClick={() => {
                                    setEditingPlan(null);
                                    setPlanDialogOpen(true);
                                }}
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
                />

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
                            <ManufacturingSelectFilter
                                value={planActive}
                                onChange={(value) => {
                                    setPlanActive(value);
                                    plansTable.setPage(1);
                                }}
                                ariaLabel={t('page.qc_inspections.is_active')}
                                options={[
                                    {
                                        value: '1',
                                        label: t('common.active'),
                                    },
                                    {
                                        value: '0',
                                        label: t('common.inactive'),
                                    },
                                ]}
                            />
                        </div>

                        {plansQuery.isError ? (
                            <ManufacturingErrorAlert
                                error={plansQuery.error}
                                onRetry={() => void plansQuery.refetch()}
                                title={t(
                                    'page.qc_inspections.plans_load_error',
                                )}
                            />
                        ) : null}

                        <ManufacturingDataTable<QcInspectionPlan>
                            columns={planColumns}
                            data={plansQuery.data?.data ?? []}
                            meta={plansQuery.data?.meta}
                            table={plansTable}
                            isLoading={plansQuery.isLoading}
                            entityName={t('page.qc_inspections.tab_plans')}
                            onAdd={
                                can('qc_inspection.create')
                                    ? () => {
                                          setEditingPlan(null);
                                          setPlanDialogOpen(true);
                                      }
                                    : undefined
                            }
                            onEdit={
                                can('qc_inspection.edit')
                                    ? (plan) => {
                                          setEditingPlan(plan);
                                          setPlanDialogOpen(true);
                                      }
                                    : undefined
                            }
                            onDelete={
                                can('qc_inspection.delete')
                                    ? (plan) => setDeletingPlan(plan)
                                    : undefined
                            }
                            searchPlaceholder={t(
                                'page.qc_inspections.plan_search_placeholder',
                            )}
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
                            entityName={t(
                                'page.qc_inspections.tab_inspections',
                            )}
                            onAdd={
                                can('qc_inspection.create')
                                    ? () => setInspectionDialogOpen(true)
                                    : undefined
                            }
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
            </div>

            {planDialogOpen ? (
                <QcPlanFormDialog
                    record={editingPlan}
                    isSaving={savePlanMutation.isPending}
                    onClose={() => {
                        setPlanDialogOpen(false);
                        setEditingPlan(null);
                    }}
                    onSubmit={(payload) => savePlanMutation.mutate(payload)}
                />
            ) : null}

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

            <ManufacturingDeleteDialog
                open={deletingPlan !== null}
                title={t('page.qc_inspections.delete_plan_title')}
                description={t('page.qc_inspections.delete_plan_confirm', {
                    code: deletingPlan?.code ?? '',
                })}
                isDeleting={deletePlanMutation.isPending}
                onClose={() => setDeletingPlan(null)}
                onConfirm={() => {
                    if (deletingPlan !== null) {
                        deletePlanMutation.mutate(deletingPlan);
                    }
                }}
            />
        </AppLayout>
    );
}
