'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageHeader } from '@/components/common/PageHeader';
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
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import {
    usePerformanceCrud,
    usePerformanceList,
} from '@/hooks/usePerformanceList';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { createActionsColumn } from '@/utils/columns';
import { formatNumber } from '@/utils/formatters';

export type KpiIndicator = {
    id: number;
    ulid: string;
    code: string;
    name: string;
    weight: string;
    max_score: string;
    is_active: boolean;
};

type IndicatorForm = {
    code: string;
    name: string;
    weight: string;
    max_score: string;
    is_active: boolean;
};

const EMPTY_FORM: IndicatorForm = {
    code: '',
    name: '',
    weight: '',
    max_score: '100',
    is_active: true,
};

const ENDPOINT = '/api/kpi-indicators';

export default function HrmKpiIndicatorsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<KpiIndicator | null>(null);
    const [form, setForm] = useState<IndicatorForm>(EMPTY_FORM);
    const [deleting, setDeleting] = useState<KpiIndicator | null>(null);

    const { query, tableProps } = usePerformanceList<KpiIndicator>(
        'hrm-kpi-indicators',
        ENDPOINT,
    );

    const { saveMutation, deleteMutation } = usePerformanceCrud<
        KpiIndicator,
        IndicatorForm
    >('hrm-kpi-indicators', ENDPOINT, {
        onSaved: () => {
            setDialogOpen(false);
            setEditing(null);
        },
        onDeleted: () => setDeleting(null),
    });

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setDialogOpen(true);
    };

    const openEdit = (record: KpiIndicator) => {
        setEditing(record);
        setForm({
            code: record.code,
            name: record.name,
            weight: record.weight,
            max_score: record.max_score,
            is_active: record.is_active,
        });
        setDialogOpen(true);
    };

    const columns = useMemo<ColumnDef<KpiIndicator>[]>(() => {
        const base: ColumnDef<KpiIndicator>[] = [
            {
                accessorKey: 'code',
                header: t('performance.ui.column.code'),
                meta: {
                    headerLabel: t('performance.ui.column.code'),
                    mobile: 'title',
                    mobileLabel: t('performance.ui.column.code'),
                },
                cell: ({ row }) => (
                    <span className="font-medium text-foreground">
                        {row.original.code}
                    </span>
                ),
            },
            {
                accessorKey: 'name',
                header: t('performance.ui.column.name'),
                meta: {
                    headerLabel: t('performance.ui.column.name'),
                    mobile: 'subtitle',
                    mobileLabel: t('performance.ui.column.name'),
                },
            },
            {
                accessorKey: 'weight',
                header: () => (
                    <div className="text-right">
                        {t('performance.ui.column.weight')}
                    </div>
                ),
                meta: {
                    headerLabel: t('performance.ui.column.weight'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('performance.ui.column.weight'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.weight, {
                            maximumFractionDigits: 2,
                        })}
                    </div>
                ),
            },
            {
                accessorKey: 'max_score',
                header: () => (
                    <div className="text-right">
                        {t('performance.ui.column.max_score')}
                    </div>
                ),
                meta: {
                    headerLabel: t('performance.ui.column.max_score'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('performance.ui.column.max_score'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.max_score, {
                            maximumFractionDigits: 2,
                        })}
                    </div>
                ),
            },
            {
                id: 'is_active',
                header: t('performance.ui.column.active'),
                meta: {
                    headerLabel: t('performance.ui.column.active'),
                    mobile: 'badge',
                    mobileLabel: t('performance.ui.column.active'),
                },
                cell: ({ row }) => (
                    <Badge
                        variant={row.original.is_active ? 'success' : 'outline'}
                    >
                        {row.original.is_active
                            ? t('performance.ui.status.active')
                            : t('performance.ui.status.closed')}
                    </Badge>
                ),
            },
        ];

        base.push(
            createActionsColumn<KpiIndicator>({
                onEdit: (record) => openEdit(record),
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('performance.indicator.edit'),
                canDelete: () => can('performance.indicator.delete'),
            }),
        );

        return base;
    }, [t, can]);

    return (
        <AppLayout>
            <Helmet>
                <title>{t('performance.ui.page.indicators_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('performance.ui.page.indicators_title')}
                    description={t(
                        'performance.ui.page.indicators_description',
                    )}
                    actions={
                        <Button
                            onClick={openCreate}
                            disabled={!can('performance.indicator.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('performance.ui.action.new_indicator')}
                        </Button>
                    }
                />

                {query.isError && (
                    <p role="alert" className="text-sm text-destructive">
                        {t('performance.ui.load_error')}
                    </p>
                )}

                <DataTable<KpiIndicator>
                    columns={columns}
                    {...tableProps}
                    searchPlaceholder={t('common.search')}
                    entityName={t('performance.ui.page.indicators_title')}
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
                            {editing === null
                                ? t('performance.ui.action.new_indicator')
                                : t('performance.ui.page.indicators_title')}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            saveMutation.mutate({ editing, payload: form });
                        }}
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="kpi-code">
                                    {t('performance.ui.field.code')}
                                </Label>
                                <Input
                                    id="kpi-code"
                                    value={form.code}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            code: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="kpi-name">
                                    {t('performance.ui.field.indicator_name')}
                                </Label>
                                <Input
                                    id="kpi-name"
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
                            <div className="space-y-2">
                                <Label htmlFor="kpi-weight">
                                    {t('performance.ui.field.weight')}
                                </Label>
                                <Input
                                    id="kpi-weight"
                                    type="number"
                                    inputMode="decimal"
                                    min="0"
                                    max="100"
                                    step="0.0001"
                                    value={form.weight}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            weight: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="kpi-max">
                                    {t('performance.ui.field.max_score')}
                                </Label>
                                <Input
                                    id="kpi-max"
                                    type="number"
                                    inputMode="decimal"
                                    min="0"
                                    step="0.01"
                                    value={form.max_score}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            max_score: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="kpi-active"
                                checked={form.is_active}
                                onCheckedChange={(checked) =>
                                    setForm({ ...form, is_active: checked })
                                }
                            />
                            <Label htmlFor="kpi-active">
                                {t('performance.ui.field.is_active')}
                            </Label>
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

            <DeleteConfirmationDialog<KpiIndicator>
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
