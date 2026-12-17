'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { ClipboardList, Plus, ScanBarcode } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { CreateWaveDialog } from '@/components/wms/CreateWaveDialog';
import {
    useWmsListTable,
    useWmsWarehouseOptions,
    wmsPaginationProps,
} from '@/components/wms/wms-list';
import type { PaginatedResponse, PickWave } from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import {
    createActionsColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatDateTime, formatNumber } from '@/utils/formatters';

const STATUS_VARIANTS: Record<
    string,
    'neutral' | 'info' | 'warning' | 'success' | 'destructive-soft'
> = {
    draft: 'neutral',
    released: 'info',
    in_progress: 'warning',
    completed: 'success',
    cancelled: 'destructive-soft',
};

function WaveStatusBadge({ status }: { status: string }) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'outline'}>
            {t(`page.wms_pick_waves.status_${status}`)}
        </Badge>
    );
}

export default function WmsPickWavesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const {
        page,
        perPage,
        search,
        setPage,
        onPageSizeChange,
        onSearchChange,
        resetSearch,
    } = useWmsListTable();
    const [createOpen, setCreateOpen] = useState(false);

    const warehouses = useWmsWarehouseOptions('wms-pick-waves');

    const waves = useQuery({
        queryKey: ['wms-pick-waves', 'list', page, perPage, search],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<PickWave>>(
                '/api/warehouse-pick-waves',
                {
                    params: {
                        page,
                        per_page: perPage,
                        search: search === '' ? undefined : search,
                    },
                },
            );

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['wms-pick-waves'] });
    };

    const createMutation = useMutation({
        mutationFn: async (payload: {
            warehouse_id: number;
            picking_mode: string;
            staging_bin_id: number | null;
            delivery_order_ids: number[];
        }) => {
            await axios.post('/api/warehouse-pick-waves', payload);
        },
        onSuccess: () => {
            toast.success(t('page.wms_pick_waves.created'));
            setCreateOpen(false);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const releaseMutation = useMutation({
        mutationFn: async (wave: PickWave) => {
            await axios.post(`/api/warehouse-pick-waves/${wave.ulid}/release`);
        },
        onSuccess: () => {
            toast.success(t('page.wms_pick_waves.released'));
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const cancelMutation = useMutation({
        mutationFn: async (wave: PickWave) => {
            await axios.post(`/api/warehouse-pick-waves/${wave.ulid}/cancel`);
        },
        onSuccess: () => {
            toast.success(t('page.wms_pick_waves.cancelled'));
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<PickWave>[]>(
        () => [
            createTextColumn<PickWave>({
                accessorKey: 'wave_number',
                label: t('page.wms_pick_waves.wave_number'),
                primary: true,
                mobile: 'title',
                description: (wave) =>
                    wave.warehouse
                        ? `${wave.warehouse.code ?? ''} ${wave.warehouse.name}`.trim()
                        : undefined,
            }),
            {
                id: 'status',
                header: t('page.wms_pick_waves.status'),
                meta: {
                    headerLabel: t('page.wms_pick_waves.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.wms_pick_waves.status'),
                },
                cell: ({ row }) => (
                    <WaveStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'picking_mode',
                header: t('page.wms_pick_waves.picking_mode'),
                meta: {
                    headerLabel: t('page.wms_pick_waves.picking_mode'),
                    mobile: 'badge',
                    mobileLabel: t('page.wms_pick_waves.picking_mode'),
                },
                cell: ({ row }) => (
                    <Badge variant="secondary">
                        {t(
                            `page.wms_pick_waves.mode_${row.original.picking_mode}`,
                        )}
                    </Badge>
                ),
            },
            {
                accessorKey: 'tasks_count',
                ...createSortingHeader(t('page.wms_pick_waves.tasks'), {
                    align: 'right',
                }),
                meta: {
                    headerLabel: t('page.wms_pick_waves.tasks'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.wms_pick_waves.tasks'),
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {formatNumber(row.original.tasks_count ?? 0)}
                    </div>
                ),
            },
            {
                accessorKey: 'created_at',
                ...createSortingHeader(t('page.wms_pick_waves.created_at')),
                meta: {
                    headerLabel: t('page.wms_pick_waves.created_at'),
                    mobile: 'detail',
                    mobileLabel: t('page.wms_pick_waves.created_at'),
                },
                cell: ({ row }) => {
                    const createdAt = formatDateTime(row.original.created_at, {
                        fallback: '—',
                    });
                    const releasedAt = formatDateTime(
                        row.original.released_at,
                        { fallback: '—' },
                    );

                    return (
                        <div className="max-w-56 min-w-0">
                            <div className="truncate" title={createdAt}>
                                {createdAt}
                            </div>
                            <div
                                className="truncate text-xs text-muted-foreground"
                                title={releasedAt}
                            >
                                {t('page.wms_pick_waves.released_at')}:{' '}
                                {releasedAt}
                            </div>
                        </div>
                    );
                },
            },
            createActionsColumn<PickWave>({
                onView: (wave) => navigate(`/wms/pick-waves/${wave.ulid}/scan`),
            }),
        ],
        [t, navigate],
    );

    const meta = waves.data?.meta;

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.wms_pick_waves.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.wms_pick_waves.title')}
                    description={t('page.wms_pick_waves.description')}
                    actions={
                        <Button
                            onClick={() => setCreateOpen(true)}
                            disabled={!can('warehouse_pick_wave.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('page.wms_pick_waves.add')}
                        </Button>
                    }
                />

                <DataTable<PickWave>
                    columns={columns}
                    data={waves.data?.data ?? []}
                    pagination={wmsPaginationProps(meta)}
                    onPageChange={setPage}
                    onPageSizeChange={onPageSizeChange}
                    onSearchChange={onSearchChange}
                    filterValue={search}
                    searchPlaceholder={t('common.search')}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={resetSearch}
                    isLoading={waves.isLoading}
                    entityName={t('page.wms_pick_waves.title')}
                    getExtraActionItems={(wave) => [
                        <DropdownMenuItem
                            key="pick-list"
                            onClick={() =>
                                navigate(
                                    `/wms/pick-waves/${wave.ulid}/pick-list`,
                                )
                            }
                        >
                            <ClipboardList className="size-3.5" />
                            {t('page.wms_pick_waves.pick_list')}
                        </DropdownMenuItem>,
                        <DropdownMenuItem
                            key="scan"
                            onClick={() =>
                                navigate(`/wms/pick-waves/${wave.ulid}/scan`)
                            }
                        >
                            <ScanBarcode className="size-3.5" />
                            {t('page.wms_pick_waves.scan')}
                        </DropdownMenuItem>,
                        ...(wave.status === 'draft'
                            ? [
                                  <DropdownMenuItem
                                      key="release"
                                      disabled={
                                          !can('warehouse_pick_wave.release')
                                      }
                                      onClick={() =>
                                          releaseMutation.mutate(wave)
                                      }
                                  >
                                      {t('page.wms_pick_waves.release')}
                                  </DropdownMenuItem>,
                              ]
                            : []),
                        ...(['draft', 'released', 'in_progress'].includes(
                            wave.status,
                        )
                            ? [
                                  <DropdownMenuItem
                                      key="cancel"
                                      variant="destructive"
                                      disabled={
                                          !can('warehouse_pick_wave.cancel')
                                      }
                                      onClick={() =>
                                          cancelMutation.mutate(wave)
                                      }
                                  >
                                      {t('page.wms_pick_waves.cancel')}
                                  </DropdownMenuItem>,
                              ]
                            : []),
                    ]}
                />
            </div>

            {createOpen && (
                <CreateWaveDialog
                    warehouses={warehouses.data ?? []}
                    isSaving={createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={(payload) => createMutation.mutate(payload)}
                />
            )}
        </AppLayout>
    );
}
