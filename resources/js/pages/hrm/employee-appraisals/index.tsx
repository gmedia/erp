'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { CheckCheck, Plus, Send } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import {
    type ListPaginationMeta,
    paginationProps,
    useListTable,
} from '@/components/common/list-table';
import { PageHeader } from '@/components/common/PageHeader';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { PaginatedResponse } from '@/components/wms/wms-types';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumber } from '@/utils/formatters';

import type { AppraisalCycle } from '../appraisal-cycles/index';
import type { KpiIndicator } from '../kpi-indicators/index';

export type AppraisalScore = {
    kpi_indicator_id: number;
    score: string;
    weighted_score: string;
};

export type EmployeeAppraisal = {
    id: number;
    ulid: string;
    appraisal_cycle_id: number;
    employee_id: number;
    reviewer_user_id: number | null;
    status: 'draft' | 'submitted' | 'calibrated' | 'finalized';
    total_score: string | null;
    notes: string | null;
    scores: AppraisalScore[];
    cycle?: { id: number; ulid: string; name: string; status: string };
    employee?: { id: number; name: string };
};

type ScoreInputs = Record<number, string>;

type CreateForm = {
    appraisal_cycle_id: string;
    employee_id: string;
    reviewer_user_id: string;
};

const EMPTY_CREATE: CreateForm = {
    appraisal_cycle_id: '',
    employee_id: '',
    reviewer_user_id: '',
};

const ENDPOINT = '/api/employee-appraisals';

type Action = 'submit' | 'calibrate' | 'finalize';

function previewWeighted(
    score: string,
    maxScore: number,
    weight: number,
): number | null {
    const value = Number(score);

    if (score === '' || Number.isNaN(value) || maxScore <= 0) {
        return null;
    }

    return (
        Math.round(((value / maxScore) * weight + Number.EPSILON) * 100) / 100
    );
}

function StatusBadge({
    status,
}: Readonly<{ status: EmployeeAppraisal['status'] }>) {
    const { t } = useTranslation();
    const variant =
        status === 'finalized'
            ? 'success'
            : status === 'calibrated'
              ? 'default'
              : 'secondary';

    return (
        <Badge variant={variant}>{t(`performance.ui.status.${status}`)}</Badge>
    );
}

export default function HrmEmployeeAppraisalsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const queryClient = useQueryClient();
    const table = useListTable(25);

    const [cycleFilter, setCycleFilter] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const [createForm, setCreateForm] = useState<CreateForm>(EMPTY_CREATE);
    const [selected, setSelected] = useState<EmployeeAppraisal | null>(null);
    const [scoreInputs, setScoreInputs] = useState<ScoreInputs>({});
    const [pending, setPending] = useState<{
        appraisal: EmployeeAppraisal;
        action: Action;
    } | null>(null);

    const cycles = useQuery({
        queryKey: ['hrm-appraisal-cycles', 'options'],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<AppraisalCycle>>(
                '/api/appraisal-cycles',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
    });

    const indicators = useQuery({
        queryKey: ['hrm-kpi-indicators', 'active'],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<KpiIndicator>>(
                '/api/kpi-indicators',
                { params: { per_page: 100 } },
            );

            return data.data.filter((item) => item.is_active);
        },
    });

    const query = useQuery({
        queryKey: [
            'hrm-employee-appraisals',
            table.page,
            table.perPage,
            cycleFilter,
            statusFilter,
        ],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<EmployeeAppraisal>
            >(ENDPOINT, {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    appraisal_cycle_id: cycleFilter || undefined,
                    status: statusFilter || undefined,
                },
            });

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: ['hrm-employee-appraisals'],
        });
    };

    const createMutation = useMutation({
        mutationFn: async (payload: CreateForm) => {
            await axios.post(ENDPOINT, {
                appraisal_cycle_id: Number(payload.appraisal_cycle_id),
                employee_id: Number(payload.employee_id),
                reviewer_user_id: payload.reviewer_user_id
                    ? Number(payload.reviewer_user_id)
                    : null,
            });
        },
        onSuccess: () => {
            toast.success(t('performance.ui.saved'));
            setCreateOpen(false);
            setCreateForm(EMPTY_CREATE);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const saveScoresMutation = useMutation({
        mutationFn: async (appraisal: EmployeeAppraisal) => {
            const scores = Object.entries(scoreInputs)
                .filter(([, value]) => value !== '')
                .map(([id, value]) => ({
                    kpi_indicator_id: Number(id),
                    score: value,
                }));

            const { data } = await axios.put<{ data: EmployeeAppraisal }>(
                `${ENDPOINT}/${appraisal.ulid}`,
                { scores },
            );

            return data.data;
        },
        onSuccess: (updated) => {
            toast.success(t('performance.ui.saved'));
            setSelected(updated);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const transitionMutation = useMutation({
        mutationFn: async ({
            appraisal,
            action,
        }: {
            appraisal: EmployeeAppraisal;
            action: Action;
        }) => {
            const { data } = await axios.post<{ data: EmployeeAppraisal }>(
                `${ENDPOINT}/${appraisal.ulid}/${action}`,
            );

            return data.data;
        },
        onSuccess: (updated) => {
            setPending(null);
            setSelected(updated);
            invalidate();
        },
        onError: (error) => {
            setPending(null);
            toast.error(parseApiError(error).message);
        },
    });

    const isOwnAppraisal = (appraisal: EmployeeAppraisal): boolean =>
        employee?.id !== undefined && employee.id === appraisal.employee_id;

    const canCalibrate = (appraisal: EmployeeAppraisal): boolean =>
        appraisal.status === 'submitted' && !isOwnAppraisal(appraisal);

    const canFinalize = (appraisal: EmployeeAppraisal): boolean =>
        appraisal.status === 'calibrated' && can('performance.appraisal.edit');

    const openScoring = useCallback((appraisal: EmployeeAppraisal) => {
        const inputs: ScoreInputs = {};

        for (const row of appraisal.scores) {
            inputs[row.kpi_indicator_id] = String(row.score);
        }

        setScoreInputs(inputs);
        setSelected(appraisal);
    }, []);

    const selectedIndicators = useMemo(
        () => indicators.data ?? [],
        [indicators.data],
    );
    const scoringEditable =
        selected !== null &&
        selected.status === 'draft' &&
        can('performance.appraisal.edit');

    const liveTotal = useMemo(() => {
        let total = 0;

        for (const indicator of selectedIndicators) {
            const value = previewWeighted(
                scoreInputs[indicator.id] ?? '',
                Number(indicator.max_score),
                Number(indicator.weight),
            );

            if (value !== null) {
                total += value;
            }
        }

        return Math.round(total * 100) / 100;
    }, [selectedIndicators, scoreInputs]);

    const columns = useMemo<ColumnDef<EmployeeAppraisal>[]>(
        () => [
            {
                id: 'employee',
                header: t('performance.ui.column.employee'),
                meta: {
                    headerLabel: t('performance.ui.column.employee'),
                    mobile: 'title',
                    mobileLabel: t('performance.ui.column.employee'),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.employee?.name ??
                            `#${row.original.employee_id}`}
                    </span>
                ),
            },
            {
                id: 'cycle',
                header: t('performance.ui.column.cycle'),
                meta: {
                    headerLabel: t('performance.ui.column.cycle'),
                    mobile: 'subtitle',
                    mobileLabel: t('performance.ui.column.cycle'),
                },
                cell: ({ row }) => row.original.cycle?.name ?? '—',
            },
            {
                id: 'status',
                header: t('performance.ui.column.status'),
                meta: {
                    headerLabel: t('performance.ui.column.status'),
                    mobile: 'badge',
                    mobileLabel: t('performance.ui.column.status'),
                },
                cell: ({ row }) => <StatusBadge status={row.original.status} />,
            },
            {
                id: 'total',
                header: () => (
                    <div className="text-right">
                        {t('performance.ui.column.total_score')}
                    </div>
                ),
                meta: {
                    headerLabel: t('performance.ui.column.total_score'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('performance.ui.column.total_score'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.total_score, {
                            maximumFractionDigits: 2,
                        })}
                    </div>
                ),
            },
            createActionsColumn<EmployeeAppraisal>(),
        ],
        [t],
    );

    const getExtraActionItems = useCallback(
        (appraisal: EmployeeAppraisal) => [
            <DropdownMenuItem
                key="score"
                onClick={() => openScoring(appraisal)}
            >
                {t('performance.ui.field.score')}
            </DropdownMenuItem>,
        ],
        [openScoring, t],
    );

    const meta: ListPaginationMeta | undefined = query.data?.meta;
    const pendingLabel =
        pending?.action === 'submit'
            ? t('performance.ui.action.submit')
            : pending?.action === 'calibrate'
              ? t('performance.ui.action.calibrate')
              : t('performance.ui.action.finalize');

    return (
        <AppLayout>
            <Helmet>
                <title>{t('performance.ui.page.appraisals_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('performance.ui.page.appraisals_title')}
                    description={t(
                        'performance.ui.page.appraisals_description',
                    )}
                    actions={
                        <Button
                            onClick={() => {
                                setCreateForm(EMPTY_CREATE);
                                setCreateOpen(true);
                            }}
                            disabled={!can('performance.appraisal.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('performance.ui.action.new_appraisal')}
                        </Button>
                    }
                />

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <Select
                        value={cycleFilter || 'all'}
                        onValueChange={(value) => {
                            setCycleFilter(value === 'all' ? '' : value);
                            table.setPage(1);
                        }}
                    >
                        <SelectTrigger className="sm:w-64">
                            <SelectValue
                                placeholder={t(
                                    'performance.ui.filter.all_cycles',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('performance.ui.filter.all_cycles')}
                            </SelectItem>
                            {(cycles.data ?? []).map((cycle) => (
                                <SelectItem
                                    key={cycle.id}
                                    value={String(cycle.id)}
                                >
                                    {cycle.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Select
                        value={statusFilter || 'all'}
                        onValueChange={(value) => {
                            setStatusFilter(value === 'all' ? '' : value);
                            table.setPage(1);
                        }}
                    >
                        <SelectTrigger className="sm:w-56">
                            <SelectValue
                                placeholder={t(
                                    'performance.ui.filter.all_statuses',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('performance.ui.filter.all_statuses')}
                            </SelectItem>
                            {(
                                [
                                    'draft',
                                    'submitted',
                                    'calibrated',
                                    'finalized',
                                ] as const
                            ).map((status) => (
                                <SelectItem key={status} value={status}>
                                    {t(`performance.ui.status.${status}`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {query.isError && (
                    <p role="alert" className="text-sm text-destructive">
                        {t('performance.ui.load_error')}
                    </p>
                )}

                <DataTable<EmployeeAppraisal>
                    columns={columns}
                    data={query.data?.data ?? []}
                    pagination={paginationProps(meta)}
                    onPageChange={table.setPage}
                    onPageSizeChange={table.onPageSizeChange}
                    onSearchChange={table.onSearchChange}
                    filterValue={table.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        table.resetSearch();
                        setCycleFilter('');
                        setStatusFilter('');
                    }}
                    isLoading={query.isLoading}
                    searchPlaceholder={t('common.search')}
                    entityName={t('performance.ui.page.appraisals_title')}
                    getExtraActionItems={getExtraActionItems}
                />
            </div>

            <Dialog
                open={createOpen}
                onOpenChange={(open) => setCreateOpen(open)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('performance.ui.action.new_appraisal')}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            createMutation.mutate(createForm);
                        }}
                    >
                        <div className="space-y-2">
                            <Label>{t('performance.ui.field.cycle')}</Label>
                            <Select
                                value={createForm.appraisal_cycle_id}
                                onValueChange={(value) =>
                                    setCreateForm({
                                        ...createForm,
                                        appraisal_cycle_id: value,
                                    })
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue
                                        placeholder={t(
                                            'performance.ui.field.cycle',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {(cycles.data ?? []).map((cycle) => (
                                        <SelectItem
                                            key={cycle.id}
                                            value={String(cycle.id)}
                                        >
                                            {cycle.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="appraisal-employee">
                                    {t('performance.ui.field.employee_id')}
                                </Label>
                                <Input
                                    id="appraisal-employee"
                                    type="number"
                                    min="1"
                                    value={createForm.employee_id}
                                    onChange={(event) =>
                                        setCreateForm({
                                            ...createForm,
                                            employee_id: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="appraisal-reviewer">
                                    {t('performance.ui.field.reviewer_user_id')}
                                </Label>
                                <Input
                                    id="appraisal-reviewer"
                                    type="number"
                                    min="1"
                                    value={createForm.reviewer_user_id}
                                    onChange={(event) =>
                                        setCreateForm({
                                            ...createForm,
                                            reviewer_user_id:
                                                event.target.value,
                                        })
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    createMutation.isPending ||
                                    createForm.appraisal_cycle_id === ''
                                }
                            >
                                {t('common.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={selected !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelected(null);
                    }
                }}
            >
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {selected?.employee?.name ??
                                t('performance.ui.page.appraisals_title')}
                        </DialogTitle>
                    </DialogHeader>

                    {selected !== null && (
                        <div className="space-y-4">
                            <div className="flex items-center gap-3">
                                <StatusBadge status={selected.status} />
                                {selected.total_score !== null && (
                                    <span className="text-sm text-muted-foreground tabular-nums">
                                        {t('performance.ui.column.total_score')}
                                        :{' '}
                                        {formatNumber(selected.total_score, {
                                            maximumFractionDigits: 2,
                                        })}
                                    </span>
                                )}
                            </div>

                            {selectedIndicators.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('performance.ui.empty')}
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {selectedIndicators.map((indicator) => {
                                        const weighted = previewWeighted(
                                            scoreInputs[indicator.id] ?? '',
                                            Number(indicator.max_score),
                                            Number(indicator.weight),
                                        );

                                        return (
                                            <div
                                                key={indicator.id}
                                                className="grid items-center gap-3 sm:grid-cols-[1fr_8rem_8rem]"
                                            >
                                                <Label
                                                    htmlFor={`score-${indicator.id}`}
                                                >
                                                    {indicator.code} —{' '}
                                                    {indicator.name} (
                                                    {formatNumber(
                                                        indicator.weight,
                                                        {
                                                            maximumFractionDigits: 2,
                                                        },
                                                    )}
                                                    %)
                                                </Label>
                                                <Input
                                                    id={`score-${indicator.id}`}
                                                    type="number"
                                                    inputMode="decimal"
                                                    min="0"
                                                    max={indicator.max_score}
                                                    step="0.01"
                                                    disabled={!scoringEditable}
                                                    value={
                                                        scoreInputs[
                                                            indicator.id
                                                        ] ?? ''
                                                    }
                                                    onChange={(event) =>
                                                        setScoreInputs({
                                                            ...scoreInputs,
                                                            [indicator.id]:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                    aria-label={`${t('performance.ui.field.score')} ${indicator.code}`}
                                                />
                                                <span className="text-sm text-muted-foreground tabular-nums">
                                                    {t(
                                                        'performance.ui.preview.weighted',
                                                    )}
                                                    :{' '}
                                                    {weighted === null
                                                        ? '—'
                                                        : formatNumber(
                                                              weighted,
                                                              {
                                                                  maximumFractionDigits: 2,
                                                              },
                                                          )}
                                                </span>
                                            </div>
                                        );
                                    })}
                                    <p className="text-sm font-medium tabular-nums">
                                        {t('performance.ui.preview.total')}:{' '}
                                        {formatNumber(liveTotal, {
                                            maximumFractionDigits: 2,
                                        })}
                                    </p>
                                </div>
                            )}

                            <DialogFooter className="flex-wrap gap-2">
                                {scoringEditable && (
                                    <Button
                                        variant="outline"
                                        disabled={
                                            saveScoresMutation.isPending ||
                                            selectedIndicators.length === 0
                                        }
                                        onClick={() =>
                                            saveScoresMutation.mutate(selected)
                                        }
                                    >
                                        {t('performance.ui.action.save_scores')}
                                    </Button>
                                )}
                                {scoringEditable && (
                                    <Button
                                        onClick={() =>
                                            setPending({
                                                appraisal: selected,
                                                action: 'submit',
                                            })
                                        }
                                    >
                                        <Send className="size-3.5" />
                                        {t('performance.ui.action.submit')}
                                    </Button>
                                )}
                                {canCalibrate(selected) && (
                                    <Button
                                        onClick={() =>
                                            setPending({
                                                appraisal: selected,
                                                action: 'calibrate',
                                            })
                                        }
                                    >
                                        <CheckCheck className="size-3.5" />
                                        {t('performance.ui.action.calibrate')}
                                    </Button>
                                )}
                                {canFinalize(selected) && (
                                    <Button
                                        onClick={() =>
                                            setPending({
                                                appraisal: selected,
                                                action: 'finalize',
                                            })
                                        }
                                    >
                                        {t('performance.ui.action.finalize')}
                                    </Button>
                                )}
                                {selected.status === 'submitted' &&
                                    isOwnAppraisal(selected) && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'performance.ui.hint.self_calibration',
                                            )}
                                        </p>
                                    )}
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            <StatusActionDialog<Action>
                config={
                    pending === null
                        ? undefined
                        : {
                              action: pending.action,
                              label: pendingLabel,
                              title: pendingLabel,
                              description:
                                  pending.appraisal.employee?.name ?? '',
                              confirmLabel: pendingLabel,
                          }
                }
                processing={transitionMutation.isPending}
                processingLabel={t('common.saving')}
                onConfirm={() => {
                    if (pending !== null) {
                        transitionMutation.mutate(pending);
                    }
                }}
                onCancel={() => setPending(null)}
            />
        </AppLayout>
    );
}
