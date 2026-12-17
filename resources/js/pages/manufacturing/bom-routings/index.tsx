'use client';

import { useListTable } from '@/components/common/list-table';
import { buildBomLineOptions } from '@/components/manufacturing/bom-routing-options';
import { BomRoutingFormDialog } from '@/components/manufacturing/BomRoutingFormDialog';
import {
    manufacturingActiveColumn,
    manufacturingIdentityColumn,
    manufacturingNameColumn,
    manufacturingNumericColumn,
} from '@/components/manufacturing/manufacturing-columns';
import {
    ManufacturingActiveFilter,
    ManufacturingSelectFilter,
} from '@/components/manufacturing/manufacturing-ui';
import { ManufacturingCrudDataTable } from '@/components/manufacturing/ManufacturingCrudDataTable';
import { ManufacturingCrudDialogs } from '@/components/manufacturing/ManufacturingCrudDialogs';
import { ManufacturingPageShell } from '@/components/manufacturing/ManufacturingPageShell';
import { useManufacturingCrudPage } from '@/components/manufacturing/useManufacturingCrudPage';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type {
    BomRouting,
    ManufacturingPaginatedResponse,
} from '@/types/manufacturing-advanced';
import type { BomItem } from '@/types/manufacturing-bom';
import { createActionsColumn } from '@/utils/columns';
import { formatCurrency } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';

export default function BomRoutingsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(15);

    const [activeFilter, setActiveFilter] = useState('');
    const [defaultFilter, setDefaultFilter] = useState('');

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

    const crud = useManufacturingCrudPage<BomRouting>({
        resource: 'bom-routings',
        queryKey: ['bom-routings'],
        table,
        filters: {
            is_active: activeFilter,
            is_default: defaultFilter,
        },
        savedMessage: t('page.bom_routings.saved'),
        deletedMessage: t('page.bom_routings.deleted'),
    });
    const { openCreate, openEdit, setDeleting } = crud;

    const columns = useMemo<ColumnDef<BomRouting>[]>(
        () => [
            manufacturingIdentityColumn<BomRouting>(
                'code',
                t('page.bom_routings.code'),
            ),
            manufacturingNameColumn<BomRouting>(t('page.bom_routings.name')),
            {
                id: 'bom_line',
                header: t('page.bom_routings.bom_line'),
                meta: {
                    headerLabel: t('page.bom_routings.bom_line'),
                    mobile: 'detail',
                    mobileLabel: t('page.bom_routings.bom_line'),
                },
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
            manufacturingNumericColumn<BomRouting>(
                'operations_count',
                t('page.bom_routings.operations'),
                (record) => record.operations.length,
            ),
            manufacturingNumericColumn<BomRouting>(
                'standard_cost_per_unit',
                t('page.bom_routings.standard_cost_per_unit'),
                (record) => formatCurrency(record.standard_cost_per_unit),
            ),
            {
                id: 'is_default',
                header: t('page.bom_routings.is_default'),
                meta: {
                    headerLabel: t('page.bom_routings.is_default'),
                    mobile: 'badge',
                    mobileLabel: t('page.bom_routings.is_default'),
                },
                cell: ({ row }) =>
                    row.original.is_default ? (
                        <Badge variant="info">
                            {t('page.bom_routings.default')}
                        </Badge>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            manufacturingActiveColumn<BomRouting>(
                t('page.bom_routings.is_active'),
            ),
            createActionsColumn<BomRouting>({
                onEdit: openEdit,
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('bom_routing.edit'),
                canDelete: () => can('bom_routing.delete'),
            }),
        ],
        [can, lineLabels, openEdit, setDeleting, t],
    );

    return (
        <ManufacturingPageShell
            title={t('page.bom_routings.title')}
            description={t('page.bom_routings.description')}
            addLabel={t('page.bom_routings.add')}
            onAdd={openCreate}
            canCreate={can('bom_routing.create')}
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                <ManufacturingActiveFilter
                    value={activeFilter}
                    onChange={(value) => {
                        setActiveFilter(value);
                        table.setPage(1);
                    }}
                    ariaLabel={t('page.bom_routings.is_active')}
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

            <ManufacturingCrudDataTable<BomRouting>
                crud={crud}
                columns={columns}
                entityName={t('page.bom_routings.title')}
                errorTitle={t('page.bom_routings.load_error')}
                searchPlaceholder={t('page.bom_routings.search_placeholder')}
                permissionPrefix="bom_routing"
                hideAdd
                onResetFilters={() => {
                    table.resetSearch();
                    setActiveFilter('');
                    setDefaultFilter('');
                }}
            />

            <ManufacturingCrudDialogs
                crud={crud}
                deleteTitle={t('page.bom_routings.delete_title')}
                deleteDescription={(record) =>
                    t('page.bom_routings.delete_confirm', {
                        code: record.code,
                    })
                }
                renderForm={(props) => <BomRoutingFormDialog {...props} />}
            />
        </ManufacturingPageShell>
    );
}
