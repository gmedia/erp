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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
    LocationFormDialog,
    type WmsLocationEntity,
} from '@/components/wms/LocationFormDialog';
import type {
    PaginatedResponse,
    WarehouseOption,
    WmsBin,
    WmsRack,
    WmsZone,
} from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

type LocationRecord = WmsZone | WmsRack | WmsBin;

const ENDPOINTS: Record<WmsLocationEntity, string> = {
    zone: '/api/warehouse-zones',
    rack: '/api/warehouse-racks',
    bin: '/api/warehouse-bins',
};

function useWarehouses() {
    return useQuery({
        queryKey: ['wms-locations', 'warehouses'],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<WarehouseOption>
            >('/api/warehouses', { params: { per_page: 100 } });

            return data.data;
        },
    });
}

function useLocations<T>(entity: WmsLocationEntity, enabled: boolean) {
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(100);
    const [search, setSearch] = useState('');
    const [warehouseId, setWarehouseId] = useState('');

    const query = useQuery({
        queryKey: ['wms-locations', entity, page, perPage, search, warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<T>>(
                ENDPOINTS[entity],
                {
                    params: {
                        page,
                        per_page: perPage,
                        search: search === '' ? undefined : search,
                        warehouse_id:
                            warehouseId === '' ? undefined : warehouseId,
                    },
                },
            );

            return data;
        },
        enabled,
    });

    return {
        query,
        page,
        perPage,
        search,
        warehouseId,
        setPage,
        setPerPage,
        setSearch,
        setWarehouseId,
    };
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

function locationTextColumn(
    accessorKey: string,
    label: string,
    primary = false,
): ColumnDef<LocationRecord> {
    return {
        accessorKey,
        header: label,
        meta: { headerLabel: label },
        cell: ({ row }) => {
            const value = (row.original as unknown as Record<string, unknown>)[
                accessorKey
            ];
            const text =
                value === null || value === undefined || value === ''
                    ? '—'
                    : String(value);

            return (
                <div
                    className={
                        primary
                            ? 'font-medium text-foreground'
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

    const warehouses = useWarehouses();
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
            locationTextColumn('code', t('page.wms_locations.code'), true),
        ];

        if (entity === 'zone') {
            base.push(
                locationTextColumn('name', t('page.wms_locations.name')),
                locationTextColumn(
                    'zone_type',
                    t('page.wms_locations.zone_type'),
                ),
                locationTextColumn(
                    'temperature_class',
                    t('page.wms_locations.temperature_class'),
                ),
            );
        } else if (entity === 'rack') {
            base.push(
                locationTextColumn('name', t('page.wms_locations.name')),
                locationTextColumn('aisle', t('page.wms_locations.aisle')),
                locationTextColumn(
                    'max_weight_kg',
                    t('page.wms_locations.max_weight_kg'),
                ),
            );
        } else {
            base.push(
                locationTextColumn(
                    'bin_type',
                    t('page.wms_locations.bin_type'),
                ),
                locationTextColumn(
                    'pick_sequence',
                    t('page.wms_locations.pick_sequence'),
                ),
            );
        }

        base.push({
            id: 'is_active',
            header: t('page.wms_locations.is_active'),
            meta: { headerLabel: t('page.wms_locations.is_active') },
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
                    <Select
                        value={active.warehouseId || 'all'}
                        onValueChange={(value) => {
                            active.setWarehouseId(value === 'all' ? '' : value);
                            active.setPage(1);
                        }}
                    >
                        <SelectTrigger className="sm:w-72">
                            <SelectValue
                                placeholder={t(
                                    'page.wms_locations.all_warehouses',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('page.wms_locations.all_warehouses')}
                            </SelectItem>
                            {(warehouses.data ?? []).map((warehouse) => (
                                <SelectItem
                                    key={warehouse.id}
                                    value={String(warehouse.id)}
                                >
                                    {warehouse.code
                                        ? `${warehouse.code} — ${warehouse.name}`
                                        : warehouse.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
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
                    pagination={{
                        page: meta?.current_page ?? 1,
                        per_page: meta?.per_page ?? 25,
                        total: meta?.total ?? 0,
                        last_page: meta?.last_page ?? 1,
                        from: meta?.from ?? 0,
                        to: meta?.to ?? 0,
                    }}
                    onPageChange={active.setPage}
                    onPageSizeChange={(value) => {
                        active.setPerPage(value);
                        active.setPage(1);
                    }}
                    onSearchChange={(value) => {
                        active.setSearch(value);
                        active.setPage(1);
                    }}
                    filterValue={active.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        active.setSearch('');
                        active.setWarehouseId('');
                        active.setPage(1);
                    }}
                    isLoading={active.query.isLoading}
                    searchPlaceholder={t('common.search')}
                    onAdd={
                        can('warehouse_location.create')
                            ? () => {
                                  setEditing(null);
                                  setDialogOpen(true);
                              }
                            : undefined
                    }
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
                    searchPlaceholder="Search..."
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
