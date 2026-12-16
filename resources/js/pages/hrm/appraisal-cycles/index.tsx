'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageHeader } from '@/components/common/PageHeader';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { PerformanceDeleteDialog } from '@/components/hrm/PerformanceDeleteDialog';
import { PerformanceFormDialogFooter } from '@/components/hrm/PerformanceFormDialogFooter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import {
    usePerformanceCrud,
    usePerformanceList,
} from '@/hooks/usePerformanceList';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import {
    createActionsColumn,
    createCustomColumn,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatDate } from '@/utils/formatters';

export type AppraisalCycle = {
    id: number;
    ulid: string;
    name: string;
    period_start: string;
    period_end: string;
    status: 'draft' | 'active' | 'closed';
    closed_at: string | null;
};

type CycleForm = {
    name: string;
    period_start: string;
    period_end: string;
};

const EMPTY_FORM: CycleForm = { name: '', period_start: '', period_end: '' };

const ENDPOINT = '/api/appraisal-cycles';

function StatusBadge({
    status,
}: Readonly<{ status: AppraisalCycle['status'] }>) {
    const { t } = useTranslation();
    const variant =
        status === 'active'
            ? 'success'
            : status === 'closed'
              ? 'outline'
              : 'secondary';

    return (
        <Badge variant={variant}>{t(`performance.ui.status.${status}`)}</Badge>
    );
}

type Translate = ReturnType<typeof useTranslation>['t'];

function createAppraisalCycleColumns({
    t,
    can,
    onEdit,
    onDelete,
}: {
    t: Translate;
    can: (permission: string) => boolean;
    onEdit: (record: AppraisalCycle) => void;
    onDelete: (record: AppraisalCycle) => void;
}): ColumnDef<AppraisalCycle>[] {
    return [
        createTextColumn<AppraisalCycle>({
            accessorKey: 'name',
            label: t('performance.ui.column.name'),
            primary: true,
            enableSorting: false,
            mobile: 'title',
        }),
        createTextColumn<AppraisalCycle>({
            accessorKey: 'period_start',
            id: 'period',
            label: t('performance.ui.column.period'),
            enableSorting: false,
            mobile: 'subtitle',
            getValue: (row) => {
                const start = formatDate(row.period_start, { fallback: '—' });
                const end = formatDate(row.period_end, { fallback: '—' });

                return `${start} — ${end}`;
            },
        }),
        createCustomColumn<AppraisalCycle>({
            id: 'status',
            label: t('performance.ui.column.status'),
            mobile: 'badge',
            cell: (row) => <StatusBadge status={row.status} />,
        }),
        createActionsColumn<AppraisalCycle>({
            onEdit,
            onDelete,
            canEdit: (record) =>
                can('performance.cycle.edit') && record.status === 'draft',
            canDelete: (record) =>
                can('performance.cycle.delete') && record.status === 'draft',
        }),
    ];
}

export default function HrmAppraisalCyclesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<AppraisalCycle | null>(null);
    const [form, setForm] = useState<CycleForm>(EMPTY_FORM);
    const [deleting, setDeleting] = useState<AppraisalCycle | null>(null);
    const [pending, setPending] = useState<{
        cycle: AppraisalCycle;
        action: 'activate' | 'close';
    } | null>(null);

    const { query, tableProps } = usePerformanceList<AppraisalCycle>(
        'hrm-appraisal-cycles',
        ENDPOINT,
    );

    const { saveMutation, deleteMutation } = usePerformanceCrud<
        AppraisalCycle,
        CycleForm
    >('hrm-appraisal-cycles', ENDPOINT, {
        onSaved: () => {
            setDialogOpen(false);
            setEditing(null);
        },
        onDeleted: () => setDeleting(null),
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: ['hrm-appraisal-cycles'],
        });
    };

    const transitionMutation = useMutation({
        mutationFn: async ({
            cycle,
            action,
        }: {
            cycle: AppraisalCycle;
            action: 'activate' | 'close';
        }) => {
            await axios.post(`${ENDPOINT}/${cycle.ulid}/${action}`);
        },
        onSuccess: () => {
            setPending(null);
            invalidate();
        },
        onError: (error) => {
            setPending(null);
            toast.error(parseApiError(error).message);
        },
    });

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setDialogOpen(true);
    };

    const openEdit = useCallback((record: AppraisalCycle) => {
        setEditing(record);
        setForm({
            name: record.name,
            period_start: record.period_start,
            period_end: record.period_end,
        });
        setDialogOpen(true);
    }, []);

    const columns = useMemo<ColumnDef<AppraisalCycle>[]>(
        () =>
            createAppraisalCycleColumns({
                t,
                can,
                onEdit: openEdit,
                onDelete: (record) => setDeleting(record),
            }),
        [t, can, openEdit],
    );

    const getExtraActionItems = useCallback(
        (cycle: AppraisalCycle) => {
            if (!can('performance.cycle.edit')) {
                return [];
            }

            if (cycle.status === 'draft') {
                return [
                    <DropdownMenuItem
                        key="activate"
                        onClick={() =>
                            setPending({ cycle, action: 'activate' })
                        }
                    >
                        {t('performance.ui.action.activate')}
                    </DropdownMenuItem>,
                ];
            }

            if (cycle.status === 'active') {
                return [
                    <DropdownMenuItem
                        key="close"
                        onClick={() => setPending({ cycle, action: 'close' })}
                    >
                        {t('performance.ui.action.close')}
                    </DropdownMenuItem>,
                ];
            }

            return [];
        },
        [can, t],
    );

    const pendingTitle =
        pending?.action === 'activate'
            ? t('performance.ui.action.activate')
            : t('performance.ui.action.close');

    return (
        <AppLayout>
            <Helmet>
                <title>{t('performance.ui.page.cycles_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('performance.ui.page.cycles_title')}
                    description={t('performance.ui.page.cycles_description')}
                    actions={
                        <Button
                            onClick={openCreate}
                            disabled={!can('performance.cycle.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('performance.ui.action.new_cycle')}
                        </Button>
                    }
                />

                {query.isError && (
                    <p role="alert" className="text-sm text-destructive">
                        {t('performance.ui.load_error')}
                    </p>
                )}

                <DataTable<AppraisalCycle>
                    columns={columns}
                    {...tableProps}
                    searchPlaceholder={t('common.search')}
                    entityName={t('performance.ui.page.cycles_title')}
                    getExtraActionItems={getExtraActionItems}
                />
            </div>

            <Dialog
                open={dialogOpen}
                onOpenChange={(open) => {
                    if (!open) {
                        setDialogOpen(false);
                        setEditing(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('performance.ui.action.new_cycle')}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            saveMutation.mutate({ editing, payload: form });
                        }}
                    >
                        <div className="space-y-2">
                            <Label htmlFor="cycle-name">
                                {t('performance.ui.field.name')}
                            </Label>
                            <Input
                                id="cycle-name"
                                value={form.name}
                                onChange={(event) =>
                                    setForm({
                                        ...form,
                                        name: event.target.value,
                                    })
                                }
                                required
                            />
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <FilterDatePicker
                                id="cycle-start"
                                label={{
                                    key: 'performance.ui.field.period_start',
                                    fallback: 'Period start',
                                }}
                                value={form.period_start}
                                onChange={(event) =>
                                    setForm({
                                        ...form,
                                        period_start: event.target.value,
                                    })
                                }
                                required
                                align="start"
                            />
                            <FilterDatePicker
                                id="cycle-end"
                                label={{
                                    key: 'performance.ui.field.period_end',
                                    fallback: 'Period end',
                                }}
                                value={form.period_end}
                                onChange={(event) =>
                                    setForm({
                                        ...form,
                                        period_end: event.target.value,
                                    })
                                }
                                required
                                align="start"
                            />
                        </div>
                        <PerformanceFormDialogFooter
                            isSaving={saveMutation.isPending}
                            onCancel={() => setDialogOpen(false)}
                        />
                    </form>
                </DialogContent>
            </Dialog>

            <StatusActionDialog<'activate' | 'close'>
                config={
                    pending === null
                        ? undefined
                        : {
                              action: pending.action,
                              label: pendingTitle,
                              title: pendingTitle,
                              description:
                                  pending.action === 'activate'
                                      ? t('performance.ui.hint.weight_ok')
                                      : pending.cycle.name,
                              confirmLabel: pendingTitle,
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

            <PerformanceDeleteDialog
                item={deleting}
                isLoading={deleteMutation.isPending}
                onClose={() => setDeleting(null)}
                onConfirm={(record) => deleteMutation.mutate(record)}
            />
        </AppLayout>
    );
}
