'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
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
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { ScrollArea } from '@/components/ui/scroll-area';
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
import { createActionsColumn, createDateColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatDate } from '@/utils/formatters';

const PREVIEW_DAYS = 14;

type EmployeeOption = {
    id: number;
    name: string;
};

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
    const [employeePickerOpen, setEmployeePickerOpen] = useState(false);
    const [employeeSearch, setEmployeeSearch] = useState('');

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

    const employeesQuery = useQuery({
        queryKey: ['shift-rotations', 'employees', 'options'],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<EmployeeOption>>(
                '/api/employees',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
        enabled: canView && canGenerate,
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

    const toggleEmployee = (id: number) => {
        setForm((previous) => {
            const current = parseEmployeeIds(previous.employeeIds);
            const next = current.includes(id)
                ? current.filter((value) => value !== id)
                : [...current, id];

            return { ...previous, employeeIds: next.join(',') };
        });
    };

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
                t('shift_scheduling.rotations.generated', {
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
            toast.success(t('shift_scheduling.rotations.deleted'));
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
                header: t('shift_scheduling.rotations.column.employee'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling.rotations.column.employee',
                    ),
                    mobile: 'title',
                    mobileLabel: t(
                        'shift_scheduling.rotations.column.employee',
                    ),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.employee?.name ??
                            t('shift_scheduling.common.not_set')}
                    </span>
                ),
            },
            {
                id: 'pattern',
                header: t('shift_scheduling.rotations.column.pattern'),
                meta: {
                    headerLabel: t('shift_scheduling.rotations.column.pattern'),
                    mobile: 'subtitle',
                    mobileLabel: t('shift_scheduling.rotations.column.pattern'),
                },
                cell: ({ row }) =>
                    row.original.pattern?.name ??
                    t('shift_scheduling.common.not_set'),
            },
            createDateColumn<ShiftRotation>({
                accessorKey: 'start_date',
                label: t('shift_scheduling.rotations.column.start_date'),
                mobile: 'detail',
            }),
            {
                id: 'end_date',
                header: t('shift_scheduling.rotations.column.end_date'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling.rotations.column.end_date',
                    ),
                    mobile: 'detail',
                    mobileLabel: t(
                        'shift_scheduling.rotations.column.end_date',
                    ),
                },
                cell: ({ row }) =>
                    formatDate(row.original.end_date, { fallback: '—' }),
            },
            {
                id: 'status',
                header: t('shift_scheduling.rotations.column.status'),
                meta: {
                    headerLabel: t('shift_scheduling.rotations.column.status'),
                    mobile: 'badge',
                    mobileLabel: t('shift_scheduling.rotations.column.status'),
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
                            ? t('shift_scheduling.rotations.status_active')
                            : t('shift_scheduling.rotations.status_ended')}
                    </Badge>
                ),
            },
            createActionsColumn<ShiftRotation>({
                onDelete: canDelete
                    ? (record) => deleteMutation.mutate(record)
                    : undefined,
                canDelete: () => canDelete,
            }),
        ],
        [t, canDelete, deleteMutation],
    );

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling.rotations.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const meta = paginatorMeta(rotationsQuery.data);

    return (
        <AppLayout>
            <Helmet>
                <title>{t('shift_scheduling.rotations.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling.rotations.title')}
                    description={t('shift_scheduling.rotations.description')}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('shift_scheduling.rotations.generate')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 lg:grid-cols-2">
                        <div className="space-y-4">
                            <div className="space-y-2">
                                <Label>
                                    {t(
                                        'shift_scheduling.rotations.field.pattern',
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
                                                'shift_scheduling.patterns.select_shift',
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
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="rotation-employees">
                                        {t(
                                            'shift_scheduling.rotations.field.employees',
                                        )}
                                    </Label>
                                    <Popover
                                        open={employeePickerOpen}
                                        onOpenChange={(open) => {
                                            setEmployeePickerOpen(open);
                                            if (!open) {
                                                setEmployeeSearch('');
                                            }
                                        }}
                                    >
                                        <PopoverTrigger asChild>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                disabled={!canGenerate}
                                            >
                                                {t(
                                                    'shift_scheduling.rotations.select_employees',
                                                )}
                                            </Button>
                                        </PopoverTrigger>
                                        <PopoverContent
                                            align="start"
                                            className="w-72 p-2"
                                        >
                                            <Input
                                                value={employeeSearch}
                                                onChange={(event) =>
                                                    setEmployeeSearch(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder={t(
                                                    'shift_scheduling.common.search',
                                                )}
                                                aria-label={t(
                                                    'shift_scheduling.common.search',
                                                )}
                                                className="mb-2"
                                            />
                                            <ScrollArea className="max-h-60">
                                                <div className="space-y-1">
                                                    {(employeesQuery.data ?? [])
                                                        .filter((employee) =>
                                                            employee.name
                                                                .toLowerCase()
                                                                .includes(
                                                                    employeeSearch.toLowerCase(),
                                                                ),
                                                        )
                                                        .map((employee) => (
                                                            <div
                                                                key={
                                                                    employee.id
                                                                }
                                                                className="flex items-center gap-2 rounded-md px-2 py-1.5"
                                                            >
                                                                <Checkbox
                                                                    id={`rotation-employee-${employee.id}`}
                                                                    checked={employeeIds.includes(
                                                                        employee.id,
                                                                    )}
                                                                    onCheckedChange={() =>
                                                                        toggleEmployee(
                                                                            employee.id,
                                                                        )
                                                                    }
                                                                    disabled={
                                                                        !canGenerate
                                                                    }
                                                                />
                                                                <Label
                                                                    htmlFor={`rotation-employee-${employee.id}`}
                                                                    className="min-w-0 flex-1 truncate text-sm font-normal"
                                                                >
                                                                    {
                                                                        employee.name
                                                                    }
                                                                </Label>
                                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                                    #
                                                                    {
                                                                        employee.id
                                                                    }
                                                                </span>
                                                            </div>
                                                        ))}
                                                </div>
                                            </ScrollArea>
                                        </PopoverContent>
                                    </Popover>
                                </div>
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
                                <FilterDatePicker
                                    id="rotation-start"
                                    label={{
                                        key: 'shift_scheduling.rotations.field.start_date',
                                        fallback: 'Start date',
                                    }}
                                    value={form.startDate}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            startDate: event.target.value,
                                        })
                                    }
                                    disabled={!canGenerate}
                                    align="start"
                                />
                                <div className="space-y-2">
                                    <Label htmlFor="rotation-cycles">
                                        {t(
                                            'shift_scheduling.rotations.field.cycles',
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
                                                'shift_scheduling.rotations.end_from_cycles',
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
                                {t('shift_scheduling.rotations.generate')}
                            </Button>
                        </div>

                        <div className="space-y-2">
                            <h3 className="text-sm font-semibold">
                                {t('shift_scheduling.rotations.preview')}
                            </h3>
                            {preview.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'shift_scheduling.rotations.preview_empty',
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
                                                    'shift_scheduling.rotations.preview_employee',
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
                                                                      'shift_scheduling.common.off',
                                                                  )
                                                                : t(
                                                                      'shift_scheduling.common.work',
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
                    <PageBanner
                        tone="destructive"
                        title={t('shift_scheduling.common.error')}
                        action={
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                onClick={() => void rotationsQuery.refetch()}
                            >
                                {t('shift_scheduling.common.retry')}
                            </Button>
                        }
                    />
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
                    searchPlaceholder={t('shift_scheduling.common.search')}
                    entityName={t('shift_scheduling.rotations.title')}
                />

                {!rotationsQuery.isLoading &&
                    !rotationsQuery.isError &&
                    (rotationsQuery.data?.data ?? []).length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling.rotations.empty')}
                        </p>
                    )}
            </div>
        </AppLayout>
    );
}
