'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Play, Plus, Square } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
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
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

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

    const openEdit = (record: AppraisalCycle) => {
        setEditing(record);
        setForm({
            name: record.name,
            period_start: record.period_start,
            period_end: record.period_end,
        });
        setDialogOpen(true);
    };

    const columns = useMemo<ColumnDef<AppraisalCycle>[]>(() => {
        const base: ColumnDef<AppraisalCycle>[] = [
            {
                accessorKey: 'name',
                header: t('performance.ui.column.name'),
                meta: { headerLabel: t('performance.ui.column.name') },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.name}
                    </span>
                ),
            },
            {
                id: 'period',
                header: t('performance.ui.column.period'),
                meta: { headerLabel: t('performance.ui.column.period') },
                cell: ({ row }) =>
                    `${row.original.period_start} — ${row.original.period_end}`,
            },
            {
                id: 'status',
                header: t('performance.ui.column.status'),
                meta: { headerLabel: t('performance.ui.column.status') },
                cell: ({ row }) => <StatusBadge status={row.original.status} />,
            },
            {
                id: 'lifecycle',
                header: '',
                meta: { headerLabel: '' },
                cell: ({ row }) => {
                    const cycle = row.original;

                    if (!can('performance.cycle.edit')) {
                        return null;
                    }

                    if (cycle.status === 'draft') {
                        return (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setPending({ cycle, action: 'activate' })
                                }
                            >
                                <Play className="size-3.5" />
                                {t('performance.ui.action.activate')}
                            </Button>
                        );
                    }

                    if (cycle.status === 'active') {
                        return (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setPending({ cycle, action: 'close' })
                                }
                            >
                                <Square className="size-3.5" />
                                {t('performance.ui.action.close')}
                            </Button>
                        );
                    }

                    return null;
                },
            },
        ];

        base.push(
            createActionsColumn<AppraisalCycle>({
                onEdit: (record) => openEdit(record),
                onDelete: (record) => setDeleting(record),
                canEdit: (record) =>
                    can('performance.cycle.edit') && record.status === 'draft',
                canDelete: (record) =>
                    can('performance.cycle.delete') &&
                    record.status === 'draft',
            }),
        );

        return base;
    }, [t, can]);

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
                    onAdd={
                        can('performance.cycle.create') ? openCreate : undefined
                    }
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
                            <div className="space-y-2">
                                <Label htmlFor="cycle-start">
                                    {t('performance.ui.field.period_start')}
                                </Label>
                                <Input
                                    id="cycle-start"
                                    type="date"
                                    value={form.period_start}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            period_start: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="cycle-end">
                                    {t('performance.ui.field.period_end')}
                                </Label>
                                <Input
                                    id="cycle-end"
                                    type="date"
                                    value={form.period_end}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            period_end: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDialogOpen(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={saveMutation.isPending}
                            >
                                {t('common.save')}
                            </Button>
                        </DialogFooter>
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

            <DeleteConfirmationDialog<AppraisalCycle>
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                item={deleting}
                isLoading={deleteMutation.isPending}
                title={t('performance.ui.delete_title')}
                getDeleteMessage={(item) =>
                    t('performance.ui.delete_confirm', { name: item.name })
                }
                onConfirm={() => {
                    if (deleting !== null) {
                        deleteMutation.mutate(deleting);
                    }
                }}
            />
        </AppLayout>
    );
}
