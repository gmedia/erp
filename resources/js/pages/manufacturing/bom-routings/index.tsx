'use client';

import { useListTable } from '@/components/common/list-table';
import { PageHeader } from '@/components/common/PageHeader';
import { buildBomLineOptions } from '@/components/manufacturing/bom-routing-options';
import { BomRoutingFormDialog } from '@/components/manufacturing/BomRoutingFormDialog';
import {
    ManufacturingErrorAlert,
    ManufacturingSelectFilter,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingDeleteDialog } from '@/components/manufacturing/ManufacturingDeleteDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    BomRouting,
    ManufacturingPaginatedResponse,
} from '@/types/manufacturing-advanced';
import type { BomItem } from '@/types/manufacturing-bom';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

export default function BomRoutingsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(15);

    const [activeFilter, setActiveFilter] = useState('');
    const [defaultFilter, setDefaultFilter] = useState('');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<BomRouting | null>(null);
    const [deleting, setDeleting] = useState<BomRouting | null>(null);

    const bomsQuery = useQuery({
        queryKey: ['bom-routing-bom-lines'],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<BomItem>
            >('/api/boms', { params: { per_page: 200 } });

            return data.data;
        },
    });

    const lineLabels = useMemo(() => {
        const options = buildBomLineOptions(bomsQuery.data ?? []);

        return new Map(options.map((option) => [option.id, option.label]));
    }, [bomsQuery.data]);

    const query = useQuery({
        queryKey: [
            'bom-routings',
            table.page,
            table.perPage,
            table.search,
            activeFilter,
            defaultFilter,
        ],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<BomRouting>
            >('/api/bom-routings', {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    search: table.search === '' ? undefined : table.search,
                    is_active: activeFilter === '' ? undefined : activeFilter,
                    is_default:
                        defaultFilter === '' ? undefined : defaultFilter,
                },
            });

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['bom-routings'] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post('/api/bom-routings', payload);
            } else {
                await axios.put(`/api/bom-routings/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t('page.bom_routings.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: BomRouting) => {
            await axios.delete(`/api/bom-routings/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.bom_routings.deleted'));
            setDeleting(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<BomRouting>[]>(
        () => [
            {
                accessorKey: 'code',
                header: t('page.bom_routings.code'),
                meta: {
                    headerLabel: t('page.bom_routings.code'),
                    identity: true,
                },
                cell: ({ row }) => (
                    <div className="font-medium text-foreground">
                        {row.original.code}
                    </div>
                ),
            },
            {
                accessorKey: 'name',
                header: t('page.bom_routings.name'),
                meta: { headerLabel: t('page.bom_routings.name') },
                cell: ({ row }) => (
                    <div
                        className="max-w-56 truncate"
                        title={row.original.name}
                    >
                        {row.original.name}
                    </div>
                ),
            },
            {
                id: 'bom_line',
                header: t('page.bom_routings.bom_line'),
                meta: { headerLabel: t('page.bom_routings.bom_line') },
                cell: ({ row }) => {
                    const label = lineLabels.get(
                        row.original.bill_of_material_id,
                    );

                    return (
                        <div
                            className="max-w-72 truncate"
                            title={label ?? undefined}
                        >
                            {label ?? `#${row.original.bill_of_material_id}`}
                        </div>
                    );
                },
            },
            {
                id: 'operations_count',
                header: t('page.bom_routings.operations'),
                meta: {
                    headerLabel: t('page.bom_routings.operations'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.operations.length}
                    </div>
                ),
            },
            {
                accessorKey: 'standard_cost_per_unit',
                header: t('page.bom_routings.standard_cost_per_unit'),
                meta: {
                    headerLabel: t('page.bom_routings.standard_cost_per_unit'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {formatNumberByRegionalSettings(
                            row.original.standard_cost_per_unit,
                        )}
                    </div>
                ),
            },
            {
                id: 'is_default',
                header: t('page.bom_routings.is_default'),
                meta: { headerLabel: t('page.bom_routings.is_default') },
                cell: ({ row }) =>
                    row.original.is_default ? (
                        <Badge variant="info">
                            {t('page.bom_routings.default')}
                        </Badge>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            {
                id: 'is_active',
                header: t('page.bom_routings.is_active'),
                meta: { headerLabel: t('page.bom_routings.is_active') },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge
                        status={row.original.is_active ? 'active' : 'inactive'}
                    />
                ),
            },
            createActionsColumn<BomRouting>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('bom_routing.edit'),
                canDelete: () => can('bom_routing.delete'),
            }),
        ],
        [can, lineLabels, t],
    );

    const openCreate = () => {
        setEditing(null);
        setDialogOpen(true);
    };

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.bom_routings.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.bom_routings.title')}
                    description={t('page.bom_routings.description')}
                    actions={
                        <Button
                            onClick={openCreate}
                            disabled={!can('bom_routing.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('page.bom_routings.add')}
                        </Button>
                    }
                />

                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                    <ManufacturingSelectFilter
                        value={activeFilter}
                        onChange={(value) => {
                            setActiveFilter(value);
                            table.setPage(1);
                        }}
                        ariaLabel={t('page.bom_routings.is_active')}
                        options={[
                            { value: '1', label: t('common.active') },
                            { value: '0', label: t('common.inactive') },
                        ]}
                    />
                    <ManufacturingSelectFilter
                        value={defaultFilter}
                        onChange={(value) => {
                            setDefaultFilter(value);
                            table.setPage(1);
                        }}
                        ariaLabel={t('page.bom_routings.is_default')}
                        options={[
                            {
                                value: '1',
                                label: t('page.bom_routings.default_only'),
                            },
                            {
                                value: '0',
                                label: t('page.bom_routings.non_default_only'),
                            },
                        ]}
                    />
                </div>

                {query.isError ? (
                    <ManufacturingErrorAlert
                        error={query.error}
                        onRetry={() => void query.refetch()}
                        title={t('page.bom_routings.load_error')}
                    />
                ) : null}

                <ManufacturingDataTable<BomRouting>
                    columns={columns}
                    data={query.data?.data ?? []}
                    meta={query.data?.meta}
                    table={table}
                    isLoading={query.isLoading}
                    entityName={t('page.bom_routings.title')}
                    onAdd={can('bom_routing.create') ? openCreate : undefined}
                    onEdit={
                        can('bom_routing.edit')
                            ? (record) => {
                                  setEditing(record);
                                  setDialogOpen(true);
                              }
                            : undefined
                    }
                    onDelete={
                        can('bom_routing.delete')
                            ? (record) => setDeleting(record)
                            : undefined
                    }
                    searchPlaceholder={t(
                        'page.bom_routings.search_placeholder',
                    )}
                    onResetFilters={() => {
                        table.resetSearch();
                        setActiveFilter('');
                        setDefaultFilter('');
                    }}
                />
            </div>

            {dialogOpen ? (
                <BomRoutingFormDialog
                    record={editing}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            ) : null}

            <ManufacturingDeleteDialog
                open={deleting !== null}
                title={t('page.bom_routings.delete_title')}
                description={t('page.bom_routings.delete_confirm', {
                    code: deleting?.code ?? '',
                })}
                isDeleting={deleteMutation.isPending}
                onClose={() => setDeleting(null)}
                onConfirm={() => {
                    if (deleting !== null) {
                        deleteMutation.mutate(deleting);
                    }
                }}
            />
        </AppLayout>
    );
}
