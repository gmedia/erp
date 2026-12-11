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
import type {
    PaginatedResponse,
    PickWave,
    WarehouseOption,
} from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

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

    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(25);
    const [search, setSearch] = useState('');
    const [createOpen, setCreateOpen] = useState(false);

    const warehouses = useQuery({
        queryKey: ['wms-pick-waves', 'warehouses'],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<WarehouseOption>
            >('/api/warehouses', { params: { per_page: 100 } });

            return data.data;
        },
    });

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
                description: (wave) =>
                    wave.warehouse
                        ? `${wave.warehouse.code ?? ''} ${wave.warehouse.name}`.trim()
                        : undefined,
            }),
            {
                id: 'status',
                header: t('page.wms_pick_waves.status'),
                meta: { headerLabel: t('page.wms_pick_waves.status') },
                cell: ({ row }) => (
                    <WaveStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'picking_mode',
                header: t('page.wms_pick_waves.picking_mode'),
                meta: { headerLabel: t('page.wms_pick_waves.picking_mode') },
                cell: ({ row }) => (
                    <Badge variant="secondary">
                        {t(
                            `page.wms_pick_waves.mode_${row.original.picking_mode}`,
                        )}
                    </Badge>
                ),
            },
            createTextColumn<PickWave>({
                accessorKey: 'tasks_count',
                label: t('page.wms_pick_waves.tasks'),
            }),
            createTextColumn<PickWave>({
                accessorKey: 'created_at',
                label: t('page.wms_pick_waves.created_at'),
                description: (wave) => wave.released_at ?? undefined,
            }),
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
                    searchPlaceholder={t('common.search')}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        setSearch('');
                        setPage(1);
                    }}
                    isLoading={waves.isLoading}
                    entityName={t('page.wms_pick_waves.title')}
                    searchPlaceholder="Search..."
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
