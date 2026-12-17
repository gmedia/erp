'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { useListTable } from '@/components/common/list-table';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import {
    KONTRABON_ENDPOINT,
    KONTRABON_QUERY_KEY,
    type Kontrabon,
} from './kontrabon-helpers';
import { KontrabonAcknowledgeDialog } from './KontrabonAcknowledgeDialog';
import { createKontrabonColumns } from './KontrabonColumns';
import { KontrabonDetailDialog } from './KontrabonDetailDialog';
import { KontrabonFormDialog } from './KontrabonFormDialog';
import { KontrabonSummaryCards } from './KontrabonSummaryCards';
import { KontrabonToolbar } from './KontrabonToolbar';
import { useKontrabonMutations } from './useKontrabonMutations';

interface ListResponse {
    data: Kontrabon[];
    meta?: {
        current_page?: number;
        per_page?: number;
        total?: number;
        last_page?: number;
        from?: number;
        to?: number;
    };
}

export default function KontrabonPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(15);
    const [directionFilter, setDirectionFilter] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const [ackItem, setAckItem] = useState<Kontrabon | null>(null);
    const [completeItem, setCompleteItem] = useState<Kontrabon | null>(null);
    const [cancelItem, setCancelItem] = useState<Kontrabon | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);

    const canCreate = can('kontrabon.create');
    const canEdit = can('kontrabon.edit');
    const canAcknowledge = can('kontrabon.acknowledge');

    const query = useQuery<ListResponse>({
        queryKey: [
            ...KONTRABON_QUERY_KEY,
            'list',
            table.page,
            table.perPage,
            table.search,
            directionFilter,
            statusFilter,
            dateFrom,
            dateTo,
        ],
        queryFn: async () => {
            const response = await axios.get<ListResponse>(KONTRABON_ENDPOINT, {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    search: table.search === '' ? undefined : table.search,
                    type: directionFilter === '' ? undefined : directionFilter,
                    status: statusFilter === '' ? undefined : statusFilter,
                    date_from: dateFrom === '' ? undefined : dateFrom,
                    date_to: dateTo === '' ? undefined : dateTo,
                },
            });

            return response.data;
        },
    });

    const mutations = useKontrabonMutations();
    const columns = useMemo(() => createKontrabonColumns(), []);

    const meta = query.data?.meta;
    const pagination = {
        page: meta?.current_page ?? table.page,
        per_page: meta?.per_page ?? table.perPage,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from: meta?.from ?? 0,
        to: meta?.to ?? 0,
    };

    const handleReset = () => {
        table.resetSearch();
        setDirectionFilter('');
        setStatusFilter('');
        setDateFrom('');
        setDateTo('');
    };

    const renderRowActions = (item: Kontrabon) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setDetailUlid(item.ulid)}
            >
                {t('page.kontrabon.action.view')}
            </DropdownMenuItem>,
        ];

        if (
            canAcknowledge &&
            (item.status === 'draft' || item.status === 'submitted')
        ) {
            items.push(
                <DropdownMenuItem
                    key="acknowledge"
                    onClick={() => setAckItem(item)}
                >
                    {t('page.kontrabon.action.acknowledge')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && item.status === 'acknowledged') {
            items.push(
                <DropdownMenuItem
                    key="complete"
                    onClick={() => setCompleteItem(item)}
                >
                    {t('page.kontrabon.action.complete')}
                </DropdownMenuItem>,
            );
        }

        if (
            canEdit &&
            ['draft', 'submitted', 'acknowledged'].includes(item.status)
        ) {
            items.push(
                <DropdownMenuItem
                    key="cancel"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setCancelItem(item)}
                >
                    {t('page.kontrabon.action.cancel')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    const actionConfig = completeItem
        ? {
              action: 'complete' as const,
              label: t('page.kontrabon.action.complete'),
              title: t('page.kontrabon.complete.title'),
              description: t('page.kontrabon.complete.description'),
              confirmLabel: t('page.kontrabon.complete.submit'),
          }
        : cancelItem
          ? {
                action: 'cancel' as const,
                label: t('page.kontrabon.action.cancel'),
                title: t('page.kontrabon.cancel.title'),
                description: t('page.kontrabon.cancel.description'),
                confirmLabel: t('page.kontrabon.cancel.submit'),
            }
          : undefined;

    const processing =
        mutations.completeMutation.isPending ||
        mutations.cancelMutation.isPending;

    return (
        <>
            <Helmet>
                <title>{t('page.kontrabon.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.accounting'), href: '#' },
                    {
                        title: t('page.kontrabon.title'),
                        href: '/finance/kontrabon',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('page.kontrabon.title')}
                        description={t('page.kontrabon.description')}
                    />

                    <KontrabonSummaryCards />

                    <KontrabonToolbar
                        search={table.search}
                        onSearchChange={table.onSearchChange}
                        direction={directionFilter}
                        onDirectionChange={(value) => {
                            setDirectionFilter(value);
                            table.setPage(1);
                        }}
                        status={statusFilter}
                        onStatusChange={(value) => {
                            setStatusFilter(value);
                            table.setPage(1);
                        }}
                        dateFrom={dateFrom}
                        onDateFromChange={(value) => {
                            setDateFrom(value);
                            table.setPage(1);
                        }}
                        dateTo={dateTo}
                        onDateToChange={(value) => {
                            setDateTo(value);
                            table.setPage(1);
                        }}
                        onReset={handleReset}
                        onCreate={() => setCreateOpen(true)}
                        canCreate={canCreate}
                    />

                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('page.kontrabon.load_error')}
                            action={
                                <Button
                                    type="button"
                                    variant="link"
                                    size="sm"
                                    className="h-auto p-0 text-current"
                                    onClick={() => void query.refetch()}
                                >
                                    {t('common.refresh')}
                                </Button>
                            }
                        />
                    ) : null}

                    <DataTable<Kontrabon>
                        columns={columns}
                        data={query.data?.data ?? []}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={{}}
                        onFilterChange={() => undefined}
                        onResetFilters={handleReset}
                        exportEndpoint=""
                        hideToolbar
                        entityName={t('page.kontrabon.title')}
                        emptyState={t('page.kontrabon.empty')}
                        getExtraActionItems={renderRowActions}
                    />
                </div>
            </AppLayout>

            {createOpen ? (
                <KontrabonFormDialog
                    isSaving={mutations.createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={(payload) =>
                        mutations.createMutation.mutate(payload, {
                            onSuccess: () => setCreateOpen(false),
                        })
                    }
                />
            ) : null}

            {ackItem ? (
                <KontrabonAcknowledgeDialog
                    kontrabon={ackItem}
                    isSaving={mutations.acknowledgeMutation.isPending}
                    onClose={() => setAckItem(null)}
                    onSubmit={(payload) =>
                        mutations.acknowledgeMutation.mutate(
                            { ulid: ackItem.ulid, payload },
                            { onSuccess: () => setAckItem(null) },
                        )
                    }
                />
            ) : null}

            <KontrabonDetailDialog
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
            />

            <StatusActionDialog
                config={actionConfig}
                processing={processing}
                processingLabel={t('common.saving')}
                onConfirm={() => {
                    if (completeItem) {
                        mutations.completeMutation.mutate(completeItem.ulid, {
                            onSuccess: () => setCompleteItem(null),
                        });
                    } else if (cancelItem) {
                        mutations.cancelMutation.mutate(cancelItem.ulid, {
                            onSuccess: () => setCancelItem(null),
                        });
                    }
                }}
                onCancel={() => {
                    setCompleteItem(null);
                    setCancelItem(null);
                }}
            />
        </>
    );
}
