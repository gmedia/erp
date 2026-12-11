'use client';

import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import type {
    PaginatedResponse,
    WarehouseOption,
    WmsZone,
} from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';

type BinOccupancyRow = {
    bin_id: number;
    bin_ulid: string;
    bin_code: string;
    bin_type: string;
    is_active: boolean;
    is_pickable: boolean;
    pick_sequence: number;
    warehouse: { id: number; code: string | null; name: string } | null;
    zone: {
        id: number;
        code: string;
        name: string;
        zone_type: string;
    } | null;
    rack: { id: number; code: string; name: string } | null;
    on_hand_units: string;
    weight_used_kg: string | null;
    volume_used_m3: string | null;
    max_units: string | null;
    max_weight_kg: string | null;
    max_volume_m3: string | null;
    unit_utilization_percent: string | null;
    weight_utilization_percent: string | null;
    volume_utilization_percent: string | null;
    is_over_capacity: boolean;
    is_empty: boolean;
    is_quarantine: boolean;
};

type BinOccupancyResponse = {
    data: BinOccupancyRow[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from: number;
        to: number;
    };
    summary: {
        bins: number;
        empty_active_bins: number;
        quarantine_bins: number;
        over_capacity_bins: number;
        on_hand_units: string;
        weight_used_kg: string;
        volume_used_m3: string;
    };
};

function percent(value: string | null): string {
    return value === null ? '—' : `${value}%`;
}

function SummaryCard({
    label,
    value,
    hint,
}: Readonly<{ label: string; value: string; hint?: string }>) {
    return (
        <Card>
            <CardContent className="space-y-1 p-4">
                <div className="text-sm text-muted-foreground">{label}</div>
                <div className="text-2xl font-semibold tabular-nums">
                    {value}
                </div>
                {hint ? (
                    <div className="text-xs text-muted-foreground">{hint}</div>
                ) : null}
            </CardContent>
        </Card>
    );
}

export default function WmsBinOccupancyReportPage() {
    const { t } = useTranslation();

    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(25);
    const [search, setSearch] = useState('');
    const [warehouseId, setWarehouseId] = useState('');
    const [zoneId, setZoneId] = useState('');
    const [onlyEmpty, setOnlyEmpty] = useState(false);
    const [onlyOverCapacity, setOnlyOverCapacity] = useState(false);

    const warehouses = useQuery({
        queryKey: ['wms-bin-occupancy', 'warehouses'],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<WarehouseOption>
            >('/api/warehouses', { params: { per_page: 100 } });

            return data.data;
        },
    });

    const zones = useQuery({
        queryKey: ['wms-bin-occupancy', 'zones', warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsZone>>(
                '/api/warehouse-zones',
                {
                    params: {
                        per_page: 200,
                        warehouse_id:
                            warehouseId === '' ? undefined : warehouseId,
                    },
                },
            );

            return data.data;
        },
    });

    const report = useQuery({
        queryKey: [
            'wms-bin-occupancy',
            page,
            perPage,
            search,
            warehouseId,
            zoneId,
            onlyEmpty,
            onlyOverCapacity,
        ],
        queryFn: async () => {
            const { data } = await axios.get<BinOccupancyResponse>(
                '/api/reports/wms-bin-occupancy',
                {
                    params: {
                        page,
                        per_page: perPage,
                        search: search === '' ? undefined : search,
                        warehouse_id:
                            warehouseId === '' ? undefined : warehouseId,
                        warehouse_zone_id: zoneId === '' ? undefined : zoneId,
                        only_empty: onlyEmpty ? 1 : undefined,
                        only_over_capacity: onlyOverCapacity ? 1 : undefined,
                    },
                },
            );

            return data;
        },
    });

    const columns = useMemo<ColumnDef<BinOccupancyRow>[]>(
        () => [
            {
                accessorKey: 'bin_code',
                header: t('page.wms_bin_occupancy.bin'),
                meta: { headerLabel: t('page.wms_bin_occupancy.bin') },
                cell: ({ row }) => (
                    <div className="min-w-0">
                        <div className="font-medium text-foreground">
                            {row.original.bin_code}
                        </div>
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.warehouse?.code ?? ''}{' '}
                            {row.original.zone?.code ?? ''}{' '}
                            {row.original.rack?.code ?? ''}
                        </div>
                    </div>
                ),
            },
            {
                id: 'bin_type',
                header: t('page.wms_bin_occupancy.bin_type'),
                meta: { headerLabel: t('page.wms_bin_occupancy.bin_type') },
                cell: ({ row }) => (
                    <Badge variant="secondary">{row.original.bin_type}</Badge>
                ),
            },
            {
                accessorKey: 'on_hand_units',
                header: t('page.wms_bin_occupancy.on_hand_units'),
                meta: {
                    headerLabel: t('page.wms_bin_occupancy.on_hand_units'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.on_hand_units}
                    </div>
                ),
            },
            {
                accessorKey: 'unit_utilization_percent',
                header: t('page.wms_bin_occupancy.unit_utilization'),
                meta: {
                    headerLabel: t('page.wms_bin_occupancy.unit_utilization'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {percent(row.original.unit_utilization_percent)}
                    </div>
                ),
            },
            {
                accessorKey: 'weight_used_kg',
                header: t('page.wms_bin_occupancy.weight'),
                meta: {
                    headerLabel: t('page.wms_bin_occupancy.weight'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.weight_used_kg ?? '—'}{' '}
                        <span className="text-xs text-muted-foreground">
                            {percent(row.original.weight_utilization_percent)}
                        </span>
                    </div>
                ),
            },
            {
                accessorKey: 'volume_used_m3',
                header: t('page.wms_bin_occupancy.volume'),
                meta: {
                    headerLabel: t('page.wms_bin_occupancy.volume'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.volume_used_m3 ?? '—'}{' '}
                        <span className="text-xs text-muted-foreground">
                            {percent(row.original.volume_utilization_percent)}
                        </span>
                    </div>
                ),
            },
            {
                id: 'flags',
                header: t('page.wms_bin_occupancy.flags'),
                meta: { headerLabel: t('page.wms_bin_occupancy.flags') },
                cell: ({ row }) => (
                    <div className="flex flex-wrap gap-1">
                        {row.original.is_empty && (
                            <Badge variant="neutral">
                                {t('page.wms_bin_occupancy.empty')}
                            </Badge>
                        )}
                        {row.original.is_quarantine && (
                            <Badge variant="warning">
                                {t('page.wms_bin_occupancy.quarantine')}
                            </Badge>
                        )}
                        {row.original.is_over_capacity && (
                            <Badge variant="destructive-soft">
                                {t('page.wms_bin_occupancy.over_capacity')}
                            </Badge>
                        )}
                        {!row.original.is_active && (
                            <Badge variant="outline">
                                {t('page.wms_locations.status_inactive')}
                            </Badge>
                        )}
                    </div>
                ),
            },
        ],
        [t],
    );

    const meta = report.data?.meta;
    const summary = report.data?.summary;

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.wms_bin_occupancy.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.wms_bin_occupancy.title')}
                    description={t('page.wms_bin_occupancy.description')}
                />

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                    <SummaryCard
                        label={t('page.wms_bin_occupancy.summary_bins')}
                        value={String(summary?.bins ?? 0)}
                    />
                    <SummaryCard
                        label={t('page.wms_bin_occupancy.summary_empty')}
                        value={String(summary?.empty_active_bins ?? 0)}
                    />
                    <SummaryCard
                        label={t('page.wms_bin_occupancy.summary_quarantine')}
                        value={String(summary?.quarantine_bins ?? 0)}
                    />
                    <SummaryCard
                        label={t('page.wms_bin_occupancy.summary_over')}
                        value={String(summary?.over_capacity_bins ?? 0)}
                    />
                    <SummaryCard
                        label={t('page.wms_bin_occupancy.summary_units')}
                        value={summary?.on_hand_units ?? '0.0000'}
                        hint={t('page.wms_bin_occupancy.summary_units_hint')}
                    />
                </div>

                <div className="flex flex-col gap-3 lg:flex-row lg:flex-wrap lg:items-end">
                    <div className="space-y-1.5 lg:w-64">
                        <Label>{t('page.wms_locations.warehouse')}</Label>
                        <Select
                            value={warehouseId || 'all'}
                            onValueChange={(value) => {
                                setWarehouseId(value === 'all' ? '' : value);
                                setZoneId('');
                                setPage(1);
                            }}
                        >
                            <SelectTrigger>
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

                    <div className="space-y-1.5 lg:w-64">
                        <Label>{t('page.wms_locations.zone')}</Label>
                        <Select
                            value={zoneId || 'all'}
                            onValueChange={(value) => {
                                setZoneId(value === 'all' ? '' : value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger>
                                <SelectValue
                                    placeholder={t(
                                        'page.wms_locations.select_zone',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    {t('page.wms_bin_occupancy.all_zones')}
                                </SelectItem>
                                {(zones.data ?? []).map((zone) => (
                                    <SelectItem
                                        key={zone.id}
                                        value={String(zone.id)}
                                    >
                                        {zone.code} — {zone.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <Label
                        htmlFor="only-empty"
                        className="flex items-center gap-2 pb-2 text-sm"
                    >
                        <Switch
                            id="only-empty"
                            checked={onlyEmpty}
                            onCheckedChange={(checked) => {
                                setOnlyEmpty(checked);
                                setPage(1);
                            }}
                        />
                        {t('page.wms_bin_occupancy.only_empty')}
                    </Label>

                    <Label
                        htmlFor="only-over-capacity"
                        className="flex items-center gap-2 pb-2 text-sm"
                    >
                        <Switch
                            id="only-over-capacity"
                            checked={onlyOverCapacity}
                            onCheckedChange={(checked) => {
                                setOnlyOverCapacity(checked);
                                setPage(1);
                            }}
                        />
                        {t('page.wms_bin_occupancy.only_over_capacity')}
                    </Label>
                </div>

                {report.isError && (
                    <Alert variant="destructive">
                        <AlertTitle>
                            {t('page.wms_bin_occupancy.load_error')}
                        </AlertTitle>
                        <AlertDescription className="flex items-center justify-between gap-2">
                            <span>{parseApiError(report.error).message}</span>
                            <button
                                type="button"
                                className="text-sm font-medium underline"
                                onClick={() => void report.refetch()}
                            >
                                {t('page.wms_bin_occupancy.retry')}
                            </button>
                        </AlertDescription>
                    </Alert>
                )}

                <DataTable<BinOccupancyRow>
                    columns={columns}
                    data={report.data?.data ?? []}
                    pagination={{
                        page: meta?.current_page ?? 1,
                        per_page: meta?.per_page ?? 25,
                        total: meta?.total ?? 0,
                        last_page: meta?.last_page ?? 1,
                        from: meta?.from ?? 0,
                        to: meta?.to ?? 0,
                    }}
                    onPageChange={setPage}
                    onPageSizeChange={(value) => {
                        setPerPage(value);
                        setPage(1);
                    }}
                    onSearchChange={(value) => {
                        setSearch(value);
                        setPage(1);
                    }}
                    filterValue={search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        setSearch('');
                        setWarehouseId('');
                        setZoneId('');
                        setOnlyEmpty(false);
                        setOnlyOverCapacity(false);
                        setPage(1);
                    }}
                    isLoading={report.isLoading}
                    entityName={t('page.wms_bin_occupancy.title')}
                    searchPlaceholder={t('common.search')}
                />
            </div>
        </AppLayout>
    );
}
