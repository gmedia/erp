'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { PerformanceDeleteDialog } from '@/components/hrm/PerformanceDeleteDialog';
import { PerformanceFormDialogFooter } from '@/components/hrm/PerformanceFormDialogFooter';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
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
import {
    createActionsColumn,
    createBooleanStatusColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';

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

type Translate = ReturnType<typeof useTranslation>['t'];

function createKpiIndicatorColumns({
    t,
    can,
    onEdit,
    onDelete,
}: {
    t: Translate;
    can: (permission: string) => boolean;
    onEdit: (record: KpiIndicator) => void;
    onDelete: (record: KpiIndicator) => void;
}): ColumnDef<KpiIndicator>[] {
    return [
        createTextColumn<KpiIndicator>({
            accessorKey: 'code',
            label: t('performance.ui.column.code'),
            primary: true,
            enableSorting: false,
            mobile: 'title',
        }),
        createTextColumn<KpiIndicator>({
            accessorKey: 'name',
            label: t('performance.ui.column.name'),
            enableSorting: false,
            mobile: 'subtitle',
        }),
        createNumberColumn<KpiIndicator>({
            accessorKey: 'weight',
            label: t('performance.ui.column.weight'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createNumberColumn<KpiIndicator>({
            accessorKey: 'max_score',
            label: t('performance.ui.column.max_score'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createBooleanStatusColumn<KpiIndicator>({
            label: t('performance.ui.column.active'),
            activeLabel: t('performance.ui.status.active'),
            inactiveLabel: t('performance.ui.status.closed'),
            mobile: 'badge',
        }),
        createActionsColumn<KpiIndicator>({
            onEdit,
            onDelete,
            canEdit: () => can('performance.indicator.edit'),
            canDelete: () => can('performance.indicator.delete'),
        }),
    ];
}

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

    const openEdit = useCallback((record: KpiIndicator) => {
        setEditing(record);
        setForm({
            code: record.code,
            name: record.name,
            weight: record.weight,
            max_score: record.max_score,
            is_active: record.is_active,
        });
        setDialogOpen(true);
    }, []);

    const columns = useMemo<ColumnDef<KpiIndicator>[]>(
        () =>
            createKpiIndicatorColumns({
                t,
                can,
                onEdit: openEdit,
                onDelete: (record) => setDeleting(record),
            }),
        [t, can, openEdit],
    );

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
                        <PerformanceFormDialogFooter
                            isSaving={saveMutation.isPending}
                            onCancel={() => setDialogOpen(false)}
                        />
                    </form>
                </DialogContent>
            </Dialog>

            <PerformanceDeleteDialog
                item={deleting}
                isLoading={deleteMutation.isPending}
                onClose={() => setDeleting(null)}
                onConfirm={(record) => deleteMutation.mutate(record)}
            />
        </AppLayout>
    );
}
