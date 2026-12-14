'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { paginationProps, useListTable } from '@/components/common/list-table';
import {
    endDateFromCycles,
    paginatorMeta,
    previewSchedule,
    type Paginated,
    type ShiftPattern,
    type ShiftRotation,
} from '@/components/shift-scheduling/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createTextColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

const PREVIEW_DAYS = 14;

type GenerateForm = {
    patternUlid: string;
    employeeIds: string;
    startDate: string;
    cycles: number;
};

const EMPTY_FORM: GenerateForm = {
    patternUlid: '',
    employeeIds: '',
    startDate: '',
    cycles: 1,
};

function parseEmployeeIds(raw: string): number[] {
    return raw
        .split(',')
        .map((value) => value.trim())
        .filter((value) => value !== '')
        .map(Number)
        .filter((value) => Number.isInteger(value) && value > 0);
}

export default function ShiftRotationsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(25);

    const [form, setForm] = useState<GenerateForm>(EMPTY_FORM);

    const canView = can('shift_schedule');
    const canGenerate = can('shift_schedule.rotation.create');
    const canDelete = can('shift_schedule.rotation.delete');

    const patternsQuery = useQuery({
        queryKey: ['shift-patterns', 'options'],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<ShiftPattern>>(
                '/api/shift-patterns',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
        enabled: canView,
    });

    const rotationsQuery = useQuery({
        queryKey: ['shift-rotations', table.page, table.perPage],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<ShiftRotation>>(
                '/api/shift-rotations',
                { params: { page: table.page, per_page: table.perPage } },
            );

            return data;
        },
        enabled: canView,
    });

    const selectedPattern = useMemo(
        () =>
            (patternsQuery.data ?? []).find(
                (pattern) => pattern.ulid === form.patternUlid,
            ) ?? null,
        [patternsQuery.data, form.patternUlid],
    );

    const employeeIds = useMemo(
        () => parseEmployeeIds(form.employeeIds),
        [form.employeeIds],
    );

    const cycleDays = selectedPattern?.cycle_days ?? 0;

    const endDate = useMemo(
        () => endDateFromCycles(form.startDate, form.cycles, cycleDays),
        [form.startDate, form.cycles, cycleDays],
    );

    const preview = useMemo(
        () =>
            selectedPattern !== null && form.startDate !== ''
                ? previewSchedule(
                      form.startDate,
                      PREVIEW_DAYS,
                      selectedPattern.pattern,
                      cycleDays,
                  )
                : [],
        [selectedPattern, form.startDate, cycleDays],
    );

    const generateMutation = useMutation({
        mutationFn: async () => {
            const { data } = await axios.post<{
                message: string;
                data: { created: number; skipped: number };
            }>('/api/shift-rotations/generate', {
                shift_pattern_id: form.patternUlid,
                employee_ids: employeeIds,
                start_date: form.startDate,
                end_date: endDate,
            });

            return data;
        },
        onSuccess: (data) => {
            toast.success(
                t('shift_scheduling_ui.rotations.generated', {
                    created: String(data.data.created),
                    skipped: String(data.data.skipped),
                }),
            );
            setForm(EMPTY_FORM);
            void queryClient.invalidateQueries({
                queryKey: ['shift-rotations'],
            });
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: ShiftRotation) => {
            await axios.delete(`/api/shift-rotations/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('shift_scheduling_ui.rotations.deleted'));
            void queryClient.invalidateQueries({
                queryKey: ['shift-rotations'],
            });
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const canSubmit =
        canGenerate &&
        selectedPattern !== null &&
        employeeIds.length > 0 &&
        form.startDate !== '' &&
        form.cycles >= 1 &&
        !generateMutation.isPending;

    const columns = useMemo<ColumnDef<ShiftRotation>[]>(
        () => [
            {
                id: 'employee',
                header: t('shift_scheduling_ui.rotations.column.employee'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.rotations.column.employee',
                    ),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.employee?.name ??
                            t('shift_scheduling_ui.common.not_set')}
                    </span>
                ),
            },
            {
                id: 'pattern',
                header: t('shift_scheduling_ui.rotations.column.pattern'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.rotations.column.pattern',
                    ),
                },
                cell: ({ row }) =>
                    row.original.pattern?.name ??
                    t('shift_scheduling_ui.common.not_set'),
            },
            createTextColumn<ShiftRotation>({
                accessorKey: 'start_date',
                label: t('shift_scheduling_ui.rotations.column.start_date'),
            }),
            {
                id: 'end_date',
                header: t('shift_scheduling_ui.rotations.column.end_date'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.rotations.column.end_date',
                    ),
                },
                cell: ({ row }) =>
                    row.original.end_date ??
                    t('shift_scheduling_ui.common.not_set'),
            },
            {
                id: 'status',
                header: t('shift_scheduling_ui.rotations.column.status'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.rotations.column.status',
                    ),
                },
                cell: ({ row }) => (
                    <Badge
                        variant={
                            row.original.status === 'active'
                                ? 'success'
                                : 'outline'
                        }
                    >
                        {row.original.status === 'active'
                            ? t('shift_scheduling_ui.rotations.status_active')
                            : t('shift_scheduling_ui.rotations.status_ended')}
                    </Badge>
                ),
            },
        ],
        [t],
    );

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling_ui.rotations.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling_ui.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const meta = paginatorMeta(rotationsQuery.data);

    return (
        <AppLayout>
            <Helmet>
                <title>{t('shift_scheduling_ui.rotations.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling_ui.rotations.title')}
                    description={t('shift_scheduling_ui.rotations.description')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('shift_scheduling_ui.rotations.generate')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 lg:grid-cols-2">
                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label>
                                    {t(
                                        'shift_scheduling_ui.rotations.field.pattern',
                                    )}
                                </Label>
                                <Select
                                    value={form.patternUlid}
                                    onValueChange={(value) =>
                                        setForm({
                                            ...form,
                                            patternUlid: value,
                                        })
                                    }
                                    disabled={!canGenerate}
                                >
                                    <SelectTrigger>
                                        <SelectValue
                                            placeholder={t(
                                                'shift_scheduling_ui.patterns.select_shift',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(patternsQuery.data ?? []).map(
                                            (pattern) => (
                                                <SelectItem
                                                    key={pattern.ulid}
                                                    value={pattern.ulid}
                                                >
                                                    {pattern.name}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="rotation-employees">
                                    {t(
                                        'shift_scheduling_ui.rotations.field.employees',
                                    )}
                                </Label>
                                <Input
                                    id="rotation-employees"
                                    value={form.employeeIds}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            employeeIds: event.target.value,
                                        })
                                    }
                                    disabled={!canGenerate}
                                    inputMode="numeric"
                                />
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="rotation-start">
                                        {t(
                                            'shift_scheduling_ui.rotations.field.start_date',
                                        )}
                                    </Label>
                                    <Input
                                        id="rotation-start"
                                        type="date"
                                        value={form.startDate}
                                        onChange={(event) =>
                                            setForm({
                                                ...form,
                                                startDate: event.target.value,
                                            })
                                        }
                                        disabled={!canGenerate}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="rotation-cycles">
                                        {t(
                                            'shift_scheduling_ui.rotations.field.cycles',
                                        )}
                                    </Label>
                                    <Input
                                        id="rotation-cycles"
                                        type="number"
                                        min={1}
                                        value={form.cycles}
                                        onChange={(event) => {
                                            const next = Math.trunc(
                                                Number(event.target.value),
                                            );

                                            if (Number.isFinite(next)) {
                                                setForm({
                                                    ...form,
                                                    cycles: Math.max(next, 1),
                                                });
                                            }
                                        }}
                                        disabled={!canGenerate}
                                    />
                                    {endDate !== null && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'shift_scheduling_ui.rotations.end_from_cycles',
                                                { date: endDate },
                                            )}
                                        </p>
                                    )}
                                </div>
                            </div>

                            <Button
                                type="button"
                                onClick={() => generateMutation.mutate()}
                                disabled={!canSubmit}
                            >
                                {t('shift_scheduling_ui.rotations.generate')}
                            </Button>
                        </div>

                        <div className="space-y-2">
                            <h3 className="text-sm font-semibold">
                                {t('shift_scheduling_ui.rotations.preview')}
                            </h3>
                            {preview.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'shift_scheduling_ui.rotations.preview_empty',
                                    )}
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {employeeIds.slice(0, 5).map((id) => (
                                        <div
                                            key={id}
                                            className="rounded-md border p-2"
                                        >
                                            <p className="mb-2 text-sm font-medium">
                                                {t(
                                                    'shift_scheduling_ui.rotations.preview_employee',
                                                    { id: String(id) },
                                                )}
                                            </p>
                                            <div className="grid grid-cols-7 gap-1">
                                                {preview.map((cell) => (
                                                    <div
                                                        key={cell.date}
                                                        title={cell.date}
                                                        className={
                                                            cell.isOff
                                                                ? 'rounded bg-muted p-1 text-center text-xs text-muted-foreground'
                                                                : 'rounded bg-primary/10 p-1 text-center text-xs text-primary'
                                                        }
                                                    >
                                                        <div>
                                                            {cell.date.slice(8)}
                                                        </div>
                                                        <div>
                                                            {cell.isOff
                                                                ? t(
                                                                      'shift_scheduling_ui.common.off',
                                                                  )
                                                                : t(
                                                                      'shift_scheduling_ui.common.work',
                                                                  )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {rotationsQuery.isError && (
                    <div
                        role="alert"
                        className="flex items-center justify-between rounded-md border border-destructive/30 bg-destructive-soft p-3 text-sm"
                    >
                        <span>{t('shift_scheduling_ui.common.error')}</span>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => void rotationsQuery.refetch()}
                        >
                            {t('shift_scheduling_ui.common.retry')}
                        </Button>
                    </div>
                )}

                <DataTable<ShiftRotation>
                    columns={columns}
                    data={rotationsQuery.data?.data ?? []}
                    pagination={paginationProps(meta)}
                    onPageChange={table.setPage}
                    onPageSizeChange={table.onPageSizeChange}
                    onSearchChange={table.onSearchChange}
                    filterValue={table.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={table.resetSearch}
                    isLoading={rotationsQuery.isLoading}
                    searchPlaceholder={t('shift_scheduling_ui.common.search')}
                    onDelete={
                        canDelete
                            ? (record) =>
                                  deleteMutation.mutate(record as ShiftRotation)
                            : undefined
                    }
                    entityName={t('shift_scheduling_ui.rotations.title')}
                />

                {!rotationsQuery.isLoading &&
                    !rotationsQuery.isError &&
                    (rotationsQuery.data?.data ?? []).length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling_ui.rotations.empty')}
                        </p>
                    )}
            </div>
        </AppLayout>
    );
}
