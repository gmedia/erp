'use client';

import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';

import { useListTable } from '@/components/common/list-table';
import { ShiftListShell } from '@/components/shift-scheduling/ShiftListShell';
import {
    buildDefaultPattern,
    resizePattern,
    type Paginated,
    type PatternDay,
    type ShiftPattern,
    type WorkShiftOption,
} from '@/components/shift-scheduling/types';
import { useShiftCrudMutations } from '@/components/shift-scheduling/useShiftCrudMutations';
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
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { formatNumber } from '@/utils/formatters';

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
                {t('shift_scheduling.patterns.cycle_hint')}
            </p>
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {pattern.map((entry) => (
                    <div
                        key={entry.day}
                        className="flex items-center gap-3 rounded-md border p-2"
                    >
                        <Label
                            htmlFor={`pattern-day-${entry.day}`}
                            className="w-16 shrink-0 text-sm font-medium"
                        >
                            {t('shift_scheduling.patterns.day_label', {
                                day: String(entry.day),
                            })}
                        </Label>
                        <Switch
                            id={`pattern-day-${entry.day}`}
                            checked={!entry.is_off}
                            disabled={disabled}
                            aria-label={`${t(
                                'shift_scheduling.patterns.day_label',
                                { day: String(entry.day) },
                            )} — ${
                                entry.is_off
                                    ? t('shift_scheduling.common.off')
                                    : t('shift_scheduling.common.work')
                            }`}
                            onCheckedChange={(checked) =>
                                update(entry.day, {
                                    is_off: !checked,
                                    work_shift_id: null,
                                })
                            }
                        />
                        <span className="w-12 shrink-0 text-xs text-muted-foreground">
                            {entry.is_off
                                ? t('shift_scheduling.common.off')
                                : t('shift_scheduling.common.work')}
                        </span>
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
                                        'shift_scheduling.patterns.select_shift',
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
                            ? t('shift_scheduling.patterns.edit')
                            : t('shift_scheduling.patterns.add')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('shift_scheduling.patterns.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="space-y-2">
                        <Label htmlFor="pattern-name">
                            {t('shift_scheduling.patterns.field.name')}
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
                            {t('shift_scheduling.patterns.field.cycle_days')}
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
                        {t('shift_scheduling.patterns.field.is_active')}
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
                        {t('shift_scheduling.patterns.cycle_editor')}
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
                            {t('shift_scheduling.patterns.select_shift')}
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
                        {t('shift_scheduling.common.cancel')}
                    </Button>
                    <Button type="button" onClick={submit} disabled={isSaving}>
                        {t('shift_scheduling.common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function ShiftPatternsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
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

    const { saveMutation, deleteMutation } =
        useShiftCrudMutations<ShiftPattern>({
            endpoint: '/api/shift-patterns',
            queryKey: 'shift-patterns',
            savedKey: 'shift_scheduling.patterns.saved',
            deletedKey: 'shift_scheduling.patterns.deleted',
            editing,
            onSaved: () => {
                setDialogOpen(false);
                setEditing(null);
            },
            onDeleted: () => setDeleting(null),
        });

    const columns = useMemo<ColumnDef<ShiftPattern>[]>(
        () => [
            {
                accessorKey: 'name',
                header: t('shift_scheduling.patterns.column.name'),
                meta: {
                    headerLabel: t('shift_scheduling.patterns.column.name'),
                    mobile: 'title',
                    mobileLabel: t('shift_scheduling.patterns.column.name'),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.name}
                    </span>
                ),
            },
            {
                accessorKey: 'cycle_days',
                header: () => (
                    <div className="text-right">
                        {t('shift_scheduling.patterns.column.cycle_days')}
                    </div>
                ),
                meta: {
                    headerLabel: t(
                        'shift_scheduling.patterns.column.cycle_days',
                    ),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t(
                        'shift_scheduling.patterns.column.cycle_days',
                    ),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.cycle_days)}
                    </div>
                ),
            },
            {
                id: 'is_active',
                header: t('shift_scheduling.patterns.column.status'),
                meta: {
                    headerLabel: t('shift_scheduling.patterns.column.status'),
                    mobile: 'badge',
                    mobileLabel: t('shift_scheduling.patterns.column.status'),
                },
                cell: ({ row }) => (
                    <Badge
                        variant={row.original.is_active ? 'success' : 'outline'}
                    >
                        {row.original.is_active
                            ? t('shift_scheduling.common.active')
                            : t('shift_scheduling.common.inactive')}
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

    return (
        <ShiftListShell<ShiftPattern>
            title={t('shift_scheduling.patterns.title')}
            description={t('shift_scheduling.patterns.description')}
            headerActions={
                <Button
                    onClick={() => {
                        setEditing(null);
                        setDialogOpen(true);
                    }}
                    disabled={!can('shift_schedule.pattern.create')}
                >
                    <Plus className="size-3.5" />
                    {t('shift_scheduling.patterns.add')}
                </Button>
            }
            canView={canView}
            table={table}
            query={listQuery}
            columns={columns}
            emptyKey="shift_scheduling.patterns.empty"
            dialogs={
                dialogOpen ? (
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
                ) : null
            }
            deleting={
                deleting === null
                    ? null
                    : {
                          title: t('shift_scheduling.patterns.delete_title'),
                          description: t(
                              'shift_scheduling.patterns.delete_confirm',
                              { name: deleting.name },
                          ),
                      }
            }
            onCloseDelete={() => setDeleting(null)}
            onConfirmDelete={() => {
                if (deleting !== null) {
                    deleteMutation.mutate(deleting);
                }
            }}
        />
    );
}
