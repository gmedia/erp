'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { paginationProps, useListTable } from '@/components/common/list-table';
import {
    paginatorMeta,
    type OvertimeRule,
    type Paginated,
    type WorkShiftOption,
} from '@/components/shift-scheduling/types';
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
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

const ALL_SHIFTS = 'all';
const MULTIPLIER_MIN = 1;
const MULTIPLIER_MAX = 9.9999;

type MultiplierKey = 'weekday' | 'weekend' | 'holiday';

const MULTIPLIER_FIELDS: ReadonlyArray<{
    key: MultiplierKey;
    labelKey: 'field.weekday' | 'field.weekend' | 'field.holiday';
}> = [
    { key: 'weekday', labelKey: 'field.weekday' },
    { key: 'weekend', labelKey: 'field.weekend' },
    { key: 'holiday', labelKey: 'field.holiday' },
];

type FormState = {
    workShiftId: string;
    weekday: string;
    weekend: string;
    holiday: string;
    minMinutes: string;
    isActive: boolean;
};

function initialForm(record: OvertimeRule | null): FormState {
    return {
        workShiftId:
            record?.work_shift_id === null || record === null
                ? ALL_SHIFTS
                : String(record.work_shift_id),
        weekday: record?.weekday_multiplier ?? '1.5',
        weekend: record?.weekend_multiplier ?? '2',
        holiday: record?.holiday_multiplier ?? '3',
        minMinutes: record ? String(record.min_minutes) : '0',
        isActive: record?.is_active ?? true,
    };
}

function isValidMultiplier(value: string): boolean {
    const numeric = Number(value);

    return (
        value.trim() !== '' &&
        Number.isFinite(numeric) &&
        numeric >= MULTIPLIER_MIN &&
        numeric <= MULTIPLIER_MAX
    );
}

function OvertimeRuleFormDialog({
    record,
    shifts,
    isSaving,
    onClose,
    onSubmit,
}: {
    record: OvertimeRule | null;
    shifts: WorkShiftOption[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const [form, setForm] = useState<FormState>(() => initialForm(record));

    const multipliersValid =
        isValidMultiplier(form.weekday) &&
        isValidMultiplier(form.weekend) &&
        isValidMultiplier(form.holiday);

    const minutes = Number(form.minMinutes);
    const minutesValid =
        Number.isInteger(minutes) && minutes >= 0 && minutes <= 720;

    const submit = () => {
        if (!multipliersValid || !minutesValid) {
            return;
        }

        onSubmit({
            work_shift_id:
                form.workShiftId === ALL_SHIFTS
                    ? null
                    : Number(form.workShiftId),
            weekday_multiplier: Number(form.weekday),
            weekend_multiplier: Number(form.weekend),
            holiday_multiplier: Number(form.holiday),
            min_minutes: minutes,
            is_active: form.isActive,
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('shift_scheduling_ui.overtime.edit')
                            : t('shift_scheduling_ui.overtime.add')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('shift_scheduling_ui.overtime.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="space-y-2">
                        <Label>
                            {t('shift_scheduling_ui.overtime.field.shift')}
                        </Label>
                        <Select
                            value={form.workShiftId}
                            onValueChange={(value) =>
                                setForm({ ...form, workShiftId: value })
                            }
                            disabled={isSaving}
                        >
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_SHIFTS}>
                                    {t(
                                        'shift_scheduling_ui.overtime.all_shifts',
                                    )}
                                </SelectItem>
                                {shifts.map((shift) => (
                                    <SelectItem
                                        key={shift.id}
                                        value={String(shift.id)}
                                    >
                                        {shift.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-3">
                        {MULTIPLIER_FIELDS.map(({ key, labelKey }) => (
                            <div key={key} className="space-y-2">
                                <Label htmlFor={`overtime-${key}`}>
                                    {t(
                                        `shift_scheduling_ui.overtime.${labelKey}`,
                                    )}
                                </Label>
                                <Input
                                    id={`overtime-${key}`}
                                    type="number"
                                    step="0.0001"
                                    min={MULTIPLIER_MIN}
                                    max={MULTIPLIER_MAX}
                                    value={form[key]}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            [key]: event.target.value,
                                        })
                                    }
                                    aria-invalid={!isValidMultiplier(form[key])}
                                />
                            </div>
                        ))}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="overtime-min-minutes">
                            {t(
                                'shift_scheduling_ui.overtime.field.min_minutes',
                            )}
                        </Label>
                        <Input
                            id="overtime-min-minutes"
                            type="number"
                            min={0}
                            max={720}
                            value={form.minMinutes}
                            onChange={(event) =>
                                setForm({
                                    ...form,
                                    minMinutes: event.target.value,
                                })
                            }
                            aria-invalid={!minutesValid}
                        />
                    </div>

                    <div className="flex items-center justify-between rounded-md border p-3">
                        <Label htmlFor="overtime-active">
                            {t('shift_scheduling_ui.common.active')}
                        </Label>
                        <Switch
                            id="overtime-active"
                            checked={form.isActive}
                            onCheckedChange={(checked) =>
                                setForm({ ...form, isActive: checked })
                            }
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('shift_scheduling_ui.common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={submit}
                        disabled={
                            isSaving || !multipliersValid || !minutesValid
                        }
                    >
                        {t('shift_scheduling_ui.common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function OvertimeRulesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(25);

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<OvertimeRule | null>(null);
    const [deleting, setDeleting] = useState<OvertimeRule | null>(null);

    const canView = can('shift_schedule');

    const listQuery = useQuery({
        queryKey: ['overtime-rules', table.page, table.perPage],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<OvertimeRule>>(
                '/api/overtime-rules',
                { params: { page: table.page, per_page: table.perPage } },
            );

            return data;
        },
        enabled: canView,
    });

    const shiftsQuery = useQuery({
        queryKey: ['work-shifts', 'options'],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<WorkShiftOption>>(
                '/api/work-shifts',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
        enabled: canView,
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['overtime-rules'] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post('/api/overtime-rules', payload);
            } else {
                await axios.put(`/api/overtime-rules/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t('shift_scheduling_ui.overtime.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: OvertimeRule) => {
            await axios.delete(`/api/overtime-rules/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('shift_scheduling_ui.overtime.deleted'));
            setDeleting(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const shiftNames = useMemo(
        () =>
            new Map(
                (shiftsQuery.data ?? []).map((shift) => [shift.id, shift.name]),
            ),
        [shiftsQuery.data],
    );

    const columns = useMemo<ColumnDef<OvertimeRule>[]>(
        () => [
            {
                id: 'shift',
                header: t('shift_scheduling_ui.overtime.column.shift'),
                meta: {
                    headerLabel: t('shift_scheduling_ui.overtime.column.shift'),
                },
                cell: ({ row }) => {
                    const shiftId = row.original.work_shift_id;

                    return (
                        <span className="font-medium text-foreground">
                            {shiftId === null
                                ? t('shift_scheduling_ui.overtime.all_shifts')
                                : (shiftNames.get(shiftId) ?? `#${shiftId}`)}
                        </span>
                    );
                },
            },
            {
                accessorKey: 'weekday_multiplier',
                header: t('shift_scheduling_ui.overtime.column.weekday'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.overtime.column.weekday',
                    ),
                },
            },
            {
                accessorKey: 'weekend_multiplier',
                header: t('shift_scheduling_ui.overtime.column.weekend'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.overtime.column.weekend',
                    ),
                },
            },
            {
                accessorKey: 'holiday_multiplier',
                header: t('shift_scheduling_ui.overtime.column.holiday'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.overtime.column.holiday',
                    ),
                },
            },
            {
                accessorKey: 'min_minutes',
                header: t('shift_scheduling_ui.overtime.column.min_minutes'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.overtime.column.min_minutes',
                    ),
                },
            },
            {
                id: 'is_active',
                header: t('shift_scheduling_ui.overtime.column.status'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.overtime.column.status',
                    ),
                },
                cell: ({ row }) => (
                    <Badge
                        variant={row.original.is_active ? 'success' : 'outline'}
                    >
                        {row.original.is_active
                            ? t('shift_scheduling_ui.common.active')
                            : t('shift_scheduling_ui.common.inactive')}
                    </Badge>
                ),
            },
            createActionsColumn<OvertimeRule>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('shift_schedule.pattern.edit'),
                canDelete: () => can('shift_schedule.pattern.delete'),
            }),
        ],
        [t, can, shiftNames],
    );

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling_ui.overtime.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling_ui.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const meta = paginatorMeta(listQuery.data);

    return (
        <AppLayout>
            <Helmet>
                <title>{t('shift_scheduling_ui.overtime.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling_ui.overtime.title')}
                    description={t('shift_scheduling_ui.overtime.description')}
                    actions={
                        <Button
                            onClick={() => {
                                setEditing(null);
                                setDialogOpen(true);
                            }}
                            disabled={!can('shift_schedule.pattern.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('shift_scheduling_ui.overtime.add')}
                        </Button>
                    }
                />

                {listQuery.isError && (
                    <div
                        role="alert"
                        className="flex items-center justify-between rounded-md border border-destructive/30 bg-destructive-soft p-3 text-sm"
                    >
                        <span>{t('shift_scheduling_ui.common.error')}</span>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => void listQuery.refetch()}
                        >
                            {t('shift_scheduling_ui.common.retry')}
                        </Button>
                    </div>
                )}

                <DataTable<OvertimeRule>
                    columns={columns}
                    data={listQuery.data?.data ?? []}
                    pagination={paginationProps(meta)}
                    onPageChange={table.setPage}
                    onPageSizeChange={table.onPageSizeChange}
                    onSearchChange={table.onSearchChange}
                    filterValue={table.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={table.resetSearch}
                    isLoading={listQuery.isLoading}
                    searchPlaceholder={t('shift_scheduling_ui.common.search')}
                    entityName={t('shift_scheduling_ui.overtime.title')}
                />

                {!listQuery.isLoading &&
                    !listQuery.isError &&
                    (listQuery.data?.data ?? []).length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling_ui.overtime.empty')}
                        </p>
                    )}
            </div>

            {dialogOpen && (
                <OvertimeRuleFormDialog
                    record={editing}
                    shifts={shiftsQuery.data ?? []}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            )}

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('shift_scheduling_ui.overtime.delete_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('shift_scheduling_ui.overtime.delete_confirm')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('shift_scheduling_ui.common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                if (deleting !== null) {
                                    deleteMutation.mutate(deleting);
                                }
                            }}
                        >
                            {t('shift_scheduling_ui.common.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}
