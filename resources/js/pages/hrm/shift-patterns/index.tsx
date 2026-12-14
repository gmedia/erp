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
    buildDefaultPattern,
    paginatorMeta,
    resizePattern,
    type Paginated,
    type PatternDay,
    type ShiftPattern,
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

const MAX_CYCLE_DAYS = 366;

type FormState = {
    name: string;
    cycle_days: number;
    is_active: boolean;
    pattern: PatternDay[];
};

function initialForm(record: ShiftPattern | null): FormState {
    if (record) {
        return {
            name: record.name,
            cycle_days: record.cycle_days,
            is_active: record.is_active,
            pattern: resizePattern(record.pattern, record.cycle_days),
        };
    }

    return {
        name: '',
        cycle_days: 7,
        is_active: true,
        pattern: buildDefaultPattern(7),
    };
}

/**
 * Validasi sisi klien yang mencerminkan aturan backend: nama wajib, siklus 1..366,
 * setiap hari kerja wajib shift, hari libur tidak boleh membawa shift.
 */
function validatePattern(form: FormState): string | null {
    if (form.name.trim() === '') {
        return 'name';
    }

    if (form.cycle_days < 1 || form.cycle_days > MAX_CYCLE_DAYS) {
        return 'cycle_days';
    }

    for (const entry of form.pattern) {
        if (!entry.is_off && entry.work_shift_id === null) {
            return 'shift';
        }
    }

    return null;
}

function CycleEditor({
    pattern,
    shifts,
    onChange,
    disabled,
}: {
    pattern: PatternDay[];
    shifts: WorkShiftOption[];
    onChange: (next: PatternDay[]) => void;
    disabled: boolean;
}) {
    const { t } = useTranslation();

    const update = (day: number, patch: Partial<PatternDay>) => {
        onChange(
            pattern.map((entry) =>
                entry.day === day ? { ...entry, ...patch } : entry,
            ),
        );
    };

    return (
        <div className="space-y-2">
            <p className="text-sm text-muted-foreground">
                {t('shift_scheduling_ui.patterns.cycle_hint')}
            </p>
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {pattern.map((entry) => (
                    <div
                        key={entry.day}
                        className="flex items-center gap-3 rounded-md border p-2"
                    >
                        <span className="w-16 shrink-0 text-sm font-medium">
                            {t('shift_scheduling_ui.patterns.day_label', {
                                day: String(entry.day),
                            })}
                        </span>
                        <Button
                            type="button"
                            size="sm"
                            variant={entry.is_off ? 'outline' : 'default'}
                            disabled={disabled}
                            aria-pressed={!entry.is_off}
                            onClick={() =>
                                update(entry.day, {
                                    is_off: !entry.is_off,
                                    work_shift_id: null,
                                })
                            }
                        >
                            {entry.is_off
                                ? t('shift_scheduling_ui.common.off')
                                : t('shift_scheduling_ui.common.work')}
                        </Button>
                        <Select
                            value={
                                entry.work_shift_id === null
                                    ? ''
                                    : String(entry.work_shift_id)
                            }
                            onValueChange={(value) =>
                                update(entry.day, {
                                    work_shift_id: Number(value),
                                })
                            }
                            disabled={disabled || entry.is_off}
                        >
                            <SelectTrigger className="min-w-0 flex-1">
                                <SelectValue
                                    placeholder={t(
                                        'shift_scheduling_ui.patterns.select_shift',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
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
                ))}
            </div>
        </div>
    );
}

function PatternFormDialog({
    record,
    shifts,
    isSaving,
    onClose,
    onSubmit,
}: {
    record: ShiftPattern | null;
    shifts: WorkShiftOption[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const [form, setForm] = useState<FormState>(() => initialForm(record));
    const [error, setError] = useState<string | null>(null);

    const submit = () => {
        const problem = validatePattern(form);

        if (problem !== null) {
            setError(problem);

            return;
        }

        setError(null);
        onSubmit({
            name: form.name.trim(),
            cycle_days: form.cycle_days,
            is_active: form.is_active,
            pattern: form.pattern.map((entry) => ({
                day: entry.day,
                is_off: entry.is_off,
                work_shift_id: entry.is_off ? null : entry.work_shift_id,
            })),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-w-3xl">
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('shift_scheduling_ui.patterns.edit')
                            : t('shift_scheduling_ui.patterns.add')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('shift_scheduling_ui.patterns.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="space-y-2">
                        <Label htmlFor="pattern-name">
                            {t('shift_scheduling_ui.patterns.field.name')}
                        </Label>
                        <Input
                            id="pattern-name"
                            value={form.name}
                            onChange={(event) =>
                                setForm({ ...form, name: event.target.value })
                            }
                            maxLength={120}
                            aria-invalid={error === 'name'}
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="pattern-cycle">
                            {t('shift_scheduling_ui.patterns.field.cycle_days')}
                        </Label>
                        <Input
                            id="pattern-cycle"
                            type="number"
                            min={1}
                            max={MAX_CYCLE_DAYS}
                            value={form.cycle_days}
                            onChange={(event) => {
                                const next = Number(event.target.value);

                                if (Number.isFinite(next)) {
                                    const cycleDays = Math.min(
                                        Math.max(Math.trunc(next), 1),
                                        MAX_CYCLE_DAYS,
                                    );

                                    setForm({
                                        ...form,
                                        cycle_days: cycleDays,
                                        pattern: resizePattern(
                                            form.pattern,
                                            cycleDays,
                                        ),
                                    });
                                }
                            }}
                            aria-invalid={error === 'cycle_days'}
                        />
                    </div>
                </div>

                <div className="flex items-center justify-between rounded-md border p-3">
                    <Label htmlFor="pattern-active">
                        {t('shift_scheduling_ui.patterns.field.is_active')}
                    </Label>
                    <Switch
                        id="pattern-active"
                        checked={form.is_active}
                        onCheckedChange={(checked) =>
                            setForm({ ...form, is_active: checked })
                        }
                    />
                </div>

                <div className="space-y-2">
                    <h3 className="text-sm font-semibold">
                        {t('shift_scheduling_ui.patterns.cycle_editor')}
                    </h3>
                    <div className="max-h-[50vh] overflow-y-auto pr-1">
                        <CycleEditor
                            pattern={form.pattern}
                            shifts={shifts}
                            disabled={isSaving}
                            onChange={(pattern) =>
                                setForm({ ...form, pattern })
                            }
                        />
                    </div>
                    {error === 'shift' && (
                        <p className="text-sm text-destructive">
                            {t('shift_scheduling_ui.patterns.select_shift')}
                        </p>
                    )}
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
                    <Button type="button" onClick={submit} disabled={isSaving}>
                        {t('shift_scheduling_ui.common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function ShiftPatternsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(25);

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<ShiftPattern | null>(null);
    const [deleting, setDeleting] = useState<ShiftPattern | null>(null);

    const canView = can('shift_schedule');

    const listQuery = useQuery({
        queryKey: ['shift-patterns', table.page, table.perPage, table.search],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<ShiftPattern>>(
                '/api/shift-patterns',
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        search: table.search === '' ? undefined : table.search,
                    },
                },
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
        void queryClient.invalidateQueries({ queryKey: ['shift-patterns'] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post('/api/shift-patterns', payload);
            } else {
                await axios.put(`/api/shift-patterns/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t('shift_scheduling_ui.patterns.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: ShiftPattern) => {
            await axios.delete(`/api/shift-patterns/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('shift_scheduling_ui.patterns.deleted'));
            setDeleting(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<ShiftPattern>[]>(
        () => [
            {
                accessorKey: 'name',
                header: t('shift_scheduling_ui.patterns.column.name'),
                meta: {
                    headerLabel: t('shift_scheduling_ui.patterns.column.name'),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.name}
                    </span>
                ),
            },
            {
                accessorKey: 'cycle_days',
                header: t('shift_scheduling_ui.patterns.column.cycle_days'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.patterns.column.cycle_days',
                    ),
                },
            },
            {
                id: 'is_active',
                header: t('shift_scheduling_ui.patterns.column.status'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.patterns.column.status',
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
            createActionsColumn<ShiftPattern>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('shift_schedule.pattern.edit'),
                canDelete: () => can('shift_schedule.pattern.delete'),
            }),
        ],
        [t, can],
    );

    const meta = paginatorMeta(listQuery.data);

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling_ui.patterns.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling_ui.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout>
            <Helmet>
                <title>{t('shift_scheduling_ui.patterns.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling_ui.patterns.title')}
                    description={t('shift_scheduling_ui.patterns.description')}
                    actions={
                        <Button
                            onClick={() => {
                                setEditing(null);
                                setDialogOpen(true);
                            }}
                            disabled={!can('shift_schedule.pattern.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('shift_scheduling_ui.patterns.add')}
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

                <DataTable<ShiftPattern>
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
                    entityName={t('shift_scheduling_ui.patterns.title')}
                />

                {!listQuery.isLoading &&
                    !listQuery.isError &&
                    (listQuery.data?.data ?? []).length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling_ui.patterns.empty')}
                        </p>
                    )}
            </div>

            {dialogOpen && (
                <PatternFormDialog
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
                            {t('shift_scheduling_ui.patterns.delete_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('shift_scheduling_ui.patterns.delete_confirm', {
                                name: deleting?.name ?? '',
                            })}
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
