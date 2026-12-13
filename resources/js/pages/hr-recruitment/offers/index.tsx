'use client';

import { useMutation } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { paginationProps, useListTable } from '@/components/common/list-table';
import { PageHeader } from '@/components/common/PageHeader';
import {
    RECRUITMENT_ENDPOINTS,
    useInvalidateRecruitment,
    useRecruitmentList,
} from '@/components/hr-recruitment/api';
import { OfferFormDialog } from '@/components/hr-recruitment/OfferFormDialog';
import { OfferStatusBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentQueryError } from '@/components/hr-recruitment/RecruitmentQueryError';
import { RecruitmentTabs } from '@/components/hr-recruitment/RecruitmentTabs';
import type { JobOffer } from '@/components/hr-recruitment/types';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

export default function RecruitmentOffersPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);
    const invalidate = useInvalidateRecruitment();

    const list = useRecruitmentList<JobOffer>(
        RECRUITMENT_ENDPOINTS.offers,
        'offers',
        {
            page: table.page,
            perPage: table.perPage,
            search: table.search,
        },
    );

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<JobOffer | null>(null);

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(RECRUITMENT_ENDPOINTS.offers, payload);
            } else {
                await axios.put(
                    `${RECRUITMENT_ENDPOINTS.offers}/${editing.ulid}`,
                    payload,
                );
            }
        },
        onSuccess: () => {
            toast.success(t('page.recruitment.saved'));
            setDialogOpen(false);
            setEditing(null);
            void invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const canCreate = can('recruitment.offer.create');
    const canEdit = can('recruitment.offer.edit');

    const columns = useMemo<ColumnDef<JobOffer>[]>(
        () => [
            {
                accessorKey: 'salary',
                header: t('page.recruitment.salary'),
                meta: { headerLabel: t('page.recruitment.salary') },
                cell: ({ row }) => Number(row.original.salary).toLocaleString(),
            },
            {
                id: 'status',
                header: t('page.recruitment.status'),
                meta: { headerLabel: t('page.recruitment.status') },
                cell: ({ row }) => (
                    <OfferStatusBadge status={row.original.status} />
                ),
            },
            {
                accessorKey: 'offered_at',
                header: t('page.recruitment.offered_at'),
                meta: { headerLabel: t('page.recruitment.offered_at') },
                cell: ({ row }) => row.original.offered_at ?? '—',
            },
            {
                accessorKey: 'responded_at',
                header: t('page.recruitment.responded_at'),
                meta: { headerLabel: t('page.recruitment.responded_at') },
                cell: ({ row }) => row.original.responded_at ?? '—',
            },
            createActionsColumn<JobOffer>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                canEdit: () => canEdit,
                canDelete: () => false,
            }),
        ],
        [t, canEdit],
    );

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.recruitment.offers_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.recruitment.offers_title')}
                    description={t('page.recruitment.offers_description')}
                    actions={
                        <Button
                            onClick={() => {
                                setEditing(null);
                                setDialogOpen(true);
                            }}
                            disabled={!canCreate}
                        >
                            <Plus className="size-3.5" />
                            {t('page.recruitment.add_offer')}
                        </Button>
                    }
                />

                <RecruitmentTabs active="offers" />

                {list.isError ? (
                    <RecruitmentQueryError
                        error={list.error}
                        onRetry={() => void list.refetch()}
                        isRetrying={list.isFetching}
                    />
                ) : (
                    <DataTable<JobOffer>
                        columns={columns}
                        data={list.data?.data ?? []}
                        pagination={paginationProps(list.data?.meta)}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        filterValue={table.search}
                        filters={{}}
                        onFilterChange={() => undefined}
                        onResetFilters={table.resetSearch}
                        isLoading={list.isLoading}
                        searchPlaceholder={t(
                            'page.recruitment.search_placeholder',
                        )}
                        emptyState={t('page.recruitment.empty_offers')}
                        entityName={t('page.recruitment.offers_title')}
                    />
                )}
            </div>

            {dialogOpen && (
                <OfferFormDialog
                    record={editing}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            )}
        </AppLayout>
    );
}
