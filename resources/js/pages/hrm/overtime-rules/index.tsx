'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';

import { useListTable } from '@/components/common/list-table';
import { OvertimeRuleFormDialog } from '@/components/shift-scheduling/OvertimeRuleFormDialog';
import { ShiftListShell } from '@/components/shift-scheduling/ShiftListShell';
import { type OvertimeRule } from '@/components/shift-scheduling/types';
import { useShiftCrudMutations } from '@/components/shift-scheduling/useShiftCrudMutations';
import {
    useShiftListQuery,
    useWorkShiftOptions,
} from '@/components/shift-scheduling/useShiftQueries';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    createActionsColumn,
    createBooleanStatusColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';

type Translate = ReturnType<typeof useTranslation>['t'];

function createOvertimeRuleColumns({
    t,
    can,
    shiftNames,
    onEdit,
    onDelete,
}: {
    t: Translate;
    can: (permission: string) => boolean;
    shiftNames: Map<number, string>;
    onEdit: (record: OvertimeRule) => void;
    onDelete: (record: OvertimeRule) => void;
}): ColumnDef<OvertimeRule>[] {
    return [
        createTextColumn<OvertimeRule>({
            accessorKey: 'work_shift_id',
            id: 'shift',
            label: t('shift_scheduling.overtime.column.shift'),
            primary: true,
            enableSorting: false,
            mobile: 'title',
            getValue: (row) =>
                row.work_shift_id === null
                    ? t('shift_scheduling.overtime.all_shifts')
                    : (shiftNames.get(row.work_shift_id) ??
                      `#${row.work_shift_id}`),
        }),
        createNumberColumn<OvertimeRule>({
            accessorKey: 'weekday_multiplier',
            label: t('shift_scheduling.overtime.column.weekday'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createNumberColumn<OvertimeRule>({
            accessorKey: 'weekend_multiplier',
            label: t('shift_scheduling.overtime.column.weekend'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createNumberColumn<OvertimeRule>({
            accessorKey: 'holiday_multiplier',
            label: t('shift_scheduling.overtime.column.holiday'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createNumberColumn<OvertimeRule>({
            accessorKey: 'min_minutes',
            label: t('shift_scheduling.overtime.column.min_minutes'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createBooleanStatusColumn<OvertimeRule>({
            label: t('shift_scheduling.overtime.column.status'),
            activeLabel: t('shift_scheduling.common.active'),
            inactiveLabel: t('shift_scheduling.common.inactive'),
            mobile: 'badge',
        }),
        createActionsColumn<OvertimeRule>({
            onEdit,
            onDelete,
            canEdit: () => can('shift_schedule.pattern.edit'),
            canDelete: () => can('shift_schedule.pattern.delete'),
        }),
    ];
}

export default function OvertimeRulesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<OvertimeRule | null>(null);
    const [deleting, setDeleting] = useState<OvertimeRule | null>(null);

    const canView = can('shift_schedule');

    const listQuery = useShiftListQuery<OvertimeRule>({
        queryKey: 'overtime-rules',
        endpoint: '/api/overtime-rules',
        table,
        enabled: canView,
    });

    const shiftsQuery = useWorkShiftOptions(canView);

    const { saveMutation, deleteMutation } =
        useShiftCrudMutations<OvertimeRule>({
            endpoint: '/api/overtime-rules',
            queryKey: 'overtime-rules',
            savedKey: 'shift_scheduling.overtime.saved',
            deletedKey: 'shift_scheduling.overtime.deleted',
            editing,
            onSaved: () => {
                setDialogOpen(false);
                setEditing(null);
            },
            onDeleted: () => setDeleting(null),
        });

    const shiftNames = useMemo(
        () =>
            new Map(
                (shiftsQuery.data ?? []).map((shift) => [shift.id, shift.name]),
            ),
        [shiftsQuery.data],
    );

    const columns = useMemo<ColumnDef<OvertimeRule>[]>(
        () =>
            createOvertimeRuleColumns({
                t,
                can,
                shiftNames,
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
            }),
        [t, can, shiftNames],
    );

    return (
        <ShiftListShell<OvertimeRule>
            title={t('shift_scheduling.overtime.title')}
            description={t('shift_scheduling.overtime.description')}
            headerActions={
                <Button
                    onClick={() => {
                        setEditing(null);
                        setDialogOpen(true);
                    }}
                    disabled={!can('shift_schedule.pattern.create')}
                >
                    <Plus className="size-3.5" />
                    {t('shift_scheduling.overtime.add')}
                </Button>
            }
            canView={canView}
            table={table}
            query={listQuery}
            columns={columns}
            emptyKey="shift_scheduling.overtime.empty"
            dialogs={
                dialogOpen ? (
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
                ) : null
            }
            deleting={
                deleting === null
                    ? null
                    : {
                          title: t('shift_scheduling.overtime.delete_title'),
                          description: t(
                              'shift_scheduling.overtime.delete_confirm',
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
