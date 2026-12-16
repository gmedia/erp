'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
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
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
    LocationFormDialog,
    type WmsLocationEntity,
} from '@/components/wms/LocationFormDialog';
import { WarehouseSelect } from '@/components/wms/WarehouseSelect';
import {
    useWmsListTable,
    useWmsWarehouseOptions,
    wmsPaginationProps,
} from '@/components/wms/wms-list';
import type {
    PaginatedResponse,
    WmsBin,
    WmsRack,
    WmsZone,
} from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type { MobileColumnRole } from '@/types/table';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumber } from '@/utils/formatters';

type LocationRecord = WmsZone | WmsRack | WmsBin;

const ENDPOINTS: Record<WmsLocationEntity, string> = {
    zone: '/api/warehouse-zones',
    rack: '/api/warehouse-racks',
    bin: '/api/warehouse-bins',
};

function useLocations<T>(entity: WmsLocationEntity, enabled: boolean) {
    const table = useWmsListTable(100);
    const [warehouseId, setWarehouseId] = useState('');

    const query = useQuery({
        queryKey: [
            'wms-locations',
            entity,
            table.page,
            table.perPage,
            table.search,
            warehouseId,
        ],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<T>>(
                ENDPOINTS[entity],
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        search: table.search === '' ? undefined : table.search,
                        warehouse_id:
                            warehouseId === '' ? undefined : warehouseId,
                    },
                },
            );

            return data;
        },
        enabled,
    });

    return { query, ...table, warehouseId, setWarehouseId };
}

function StatusBadge({ active }: { active: boolean }) {
    const { t } = useTranslation();

    return (
        <Badge variant={active ? 'success' : 'outline'}>
            {active
                ? t('page.wms_locations.status_active')
                : t('page.wms_locations.status_inactive')}
        </Badge>
    );
}

function locationColumn(
    accessorKey: string,
    label: string,
    options: {
        primary?: boolean;
        mobile?: MobileColumnRole;
        numeric?: boolean;
        format?: (value: unknown) => string;
    } = {},
): ColumnDef<LocationRecord> {
    const { primary = false, mobile, numeric = false, format } = options;

    return {
        accessorKey,
        header: label,
        meta: {
            headerLabel: label,
            ...(numeric ? { numeric: true } : {}),
            ...(mobile ? { mobile, mobileLabel: label } : {}),
        },
        cell: ({ row }) => {
            const raw = (row.original as unknown as Record<string, unknown>)[
                accessorKey
            ];
            const text =
                raw === null || raw === undefined || raw === ''
                    ? '—'
                    : format
                      ? format(raw)
                      : String(raw);

            if (numeric) {
                return <div className="text-right tabular-nums">{text}</div>;
            }

            return (
                <div
                    className={
                        primary
                            ? 'text-foreground font-medium'
                            : 'max-w-56 truncate'
                    }
                    title={text}
                >
                    {text}
                </div>
            );
        },
    };
}

export default function WmsLocationsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const [entity, setEntity] = useState<WmsLocationEntity>('zone');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<LocationRecord | null>(null);
    const [deleting, setDeleting] = useState<LocationRecord | null>(null);

    const warehouses = useWmsWarehouseOptions('wms-locations');
    const zones = useLocations<WmsZone>('zone', true);
    const racks = useLocations<WmsRack>('rack', true);
    const bins = useLocations<WmsBin>('bin', true);

    const active = { zone: zones, rack: racks, bin: bins }[entity];

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['wms-locations'] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(ENDPOINTS[entity], payload);
            } else {
                await axios.put(
                    `${ENDPOINTS[entity]}/${editing.ulid}`,
                    payload,
                );
            }
        },
        onSuccess: () => {
            toast.success(t('page.wms_locations.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: LocationRecord) => {
            await axios.delete(`${ENDPOINTS[entity]}/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.wms_locations.deleted'));
            setDeleting(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<LocationRecord>[]>(() => {
        const base: ColumnDef<LocationRecord>[] = [
            locationColumn('code', t('page.wms_locations.code'), {
                primary: true,
                mobile: 'title',
            }),
        ];

        if (entity === 'zone') {
            base.push(
                locationColumn('name', t('page.wms_locations.name'), {
                    mobile: 'subtitle',
                }),
                locationColumn('zone_type', t('page.wms_locations.zone_type'), {
                    mobile: 'detail',
                    format: (value) =>
                        t(`page.wms_locations.zone_type_${String(value)}`),
                }),
                locationColumn(
                    'temperature_class',
                    t('page.wms_locations.temperature_class'),
                    {
                        mobile: 'detail',
                        format: (value) =>
                            t(
                                `page.wms_locations.temperature_${String(value)}`,
                            ),
                    },
                ),
            );
        } else if (entity === 'rack') {
            base.push(
                locationColumn('name', t('page.wms_locations.name'), {
                    mobile: 'subtitle',
                }),
                locationColumn('aisle', t('page.wms_locations.aisle'), {
                    mobile: 'detail',
                }),
                locationColumn(
                    'max_weight_kg',
                    t('page.wms_locations.max_weight_kg'),
                    {
                        numeric: true,
                        mobile: 'detail',
                        format: (value) =>
                            formatNumber(value as string | number),
                    },
                ),
            );
        } else {
            base.push(
                locationColumn('bin_type', t('page.wms_locations.bin_type'), {
                    mobile: 'detail',
                    format: (value) =>
                        t(`page.wms_locations.bin_type_${String(value)}`),
                }),
                locationColumn(
                    'pick_sequence',
                    t('page.wms_locations.pick_sequence'),
                    {
                        numeric: true,
                        mobile: 'detail',
                        format: (value) =>
                            formatNumber(value as string | number),
                    },
                ),
            );
        }

        base.push({
            id: 'is_active',
            header: t('page.wms_locations.is_active'),
            meta: {
                headerLabel: t('page.wms_locations.is_active'),
                mobile: 'badge',
                mobileLabel: t('page.wms_locations.is_active'),
            },
            cell: ({ row }) => <StatusBadge active={row.original.is_active} />,
        });

        base.push(
            createActionsColumn<LocationRecord>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('warehouse_location.edit'),
                canDelete: () => can('warehouse_location.delete'),
            }),
        );

        return base;
    }, [entity, t, can]);

    const meta = active.query.data?.meta;

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.wms_locations.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.wms_locations.title')}
                    description={t('page.wms_locations.description')}
                    actions={
                        <Button
                            onClick={() => {
                                setEditing(null);
                                setDialogOpen(true);
                            }}
                            disabled={!can('warehouse_location.create')}
                        >
                            <Plus className="size-3.5" />
                            {t(`page.wms_locations.add_${entity}`)}
                        </Button>
                    }
                />

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <WarehouseSelect
                        value={active.warehouseId}
                        onChange={(value) => {
                            active.setWarehouseId(value);
                            active.setPage(1);
                        }}
                        warehouses={warehouses.data ?? []}
                        placeholder={t('page.wms_locations.all_warehouses')}
                        allLabel={t('page.wms_locations.all_warehouses')}
                        triggerClassName="sm:w-72"
                    />
                </div>

                <Tabs
                    value={entity}
                    onValueChange={(value) =>
                        setEntity(value as WmsLocationEntity)
                    }
                >
                    <TabsList>
                        {(['zone', 'rack', 'bin'] as const).map((item) => (
                            <TabsTrigger key={item} value={item}>
                                {t(`page.wms_locations.tab_${item}s`)}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                </Tabs>

                <DataTable<LocationRecord>
                    columns={columns}
                    data={(active.query.data?.data ?? []) as LocationRecord[]}
                    pagination={wmsPaginationProps(meta)}
                    onPageChange={active.setPage}
                    onPageSizeChange={active.onPageSizeChange}
                    onSearchChange={active.onSearchChange}
                    filterValue={active.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        active.resetSearch();
                        active.setWarehouseId('');
                    }}
                    isLoading={active.query.isLoading}
                    searchPlaceholder={t('common.search')}
                    onEdit={
                        can('warehouse_location.edit')
                            ? (record) => {
                                  setEditing(record as LocationRecord);
                                  setDialogOpen(true);
                              }
                            : undefined
                    }
                    onDelete={
                        can('warehouse_location.delete')
                            ? (record) => setDeleting(record as LocationRecord)
                            : undefined
                    }
                    entityName={t(`page.wms_locations.tab_${entity}s`)}
                />
            </div>

            {dialogOpen && (
                <LocationFormDialog
                    entity={entity}
                    record={editing}
                    warehouses={warehouses.data ?? []}
                    zones={zones.query.data?.data ?? []}
                    racks={racks.query.data?.data ?? []}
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
                            {t('page.wms_locations.delete_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.wms_locations.delete_confirm', {
                                code: deleting?.code ?? '',
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                if (deleting !== null) {
                                    deleteMutation.mutate(deleting);
                                }
                            }}
                        >
                            {t('common.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}
