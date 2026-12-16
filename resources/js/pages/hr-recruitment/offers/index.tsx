'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';

import { useListTable } from '@/components/common/list-table';
import {
    RECRUITMENT_ENDPOINTS,
    useRecruitmentList,
    useRecruitmentSaveMutation,
} from '@/components/hr-recruitment/api';
import { OfferFormDialog } from '@/components/hr-recruitment/OfferFormDialog';
import { OfferStatusBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentDataTable } from '@/components/hr-recruitment/RecruitmentDataTable';
import { RecruitmentPageShell } from '@/components/hr-recruitment/RecruitmentPageShell';
import { RecruitmentQueryError } from '@/components/hr-recruitment/RecruitmentQueryError';
import type { JobOffer } from '@/components/hr-recruitment/types';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { createActionsColumn } from '@/utils/columns';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

export default function RecruitmentOffersPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);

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

    const saveMutation = useRecruitmentSaveMutation(
        RECRUITMENT_ENDPOINTS.offers,
        editing,
        () => {
            toast.success(t('page.recruitment.saved'));
            setDialogOpen(false);
            setEditing(null);
        },
    );

    const canCreate = can('recruitment.offer.create');
    const canEdit = can('recruitment.offer.edit');

    const columns = useMemo<ColumnDef<JobOffer>[]>(
        () => [
            {
                id: 'applicant',
                header: t('page.recruitment.applicant'),
                meta: {
                    headerLabel: t('page.recruitment.applicant'),
                    mobile: 'title',
                    mobileLabel: t('page.recruitment.applicant'),
                },
                enableSorting: false,
                cell: ({ row }) => {
                    const applicant = row.original.applicant;
                    const name =
                        applicant?.name ?? `#${row.original.job_applicant_id}`;
                    const vacancyTitle = applicant?.vacancy?.title;

                    return (
                        <div className="max-w-56 min-w-0">
                            <div
                                className="truncate font-medium text-foreground"
                                title={name}
                            >
                                {name}
                            </div>
                            {vacancyTitle ? (
                                <div
                                    className="truncate text-xs text-muted-foreground"
                                    title={vacancyTitle}
                                >
                                    {vacancyTitle}
                                </div>
                            ) : null}
                        </div>
                    );
                },
            },
            {
                accessorKey: 'salary',
                header: () => (
                    <div className="text-right">
                        {t('page.recruitment.salary')}
                    </div>
                ),
                meta: {
                    headerLabel: t('page.recruitment.salary'),
                    numeric: true,
                    mobile: 'amount',
                    mobileLabel: t('page.recruitment.salary'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatCurrency(row.original.salary)}
                    </div>
                ),
            },
            {
                id: 'status',
                header: t('page.recruitment.status'),
                meta: {
                    headerLabel: t('page.recruitment.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.recruitment.status'),
                },
                cell: ({ row }) => (
                    <OfferStatusBadge status={row.original.status} />
                ),
            },
            {
                accessorKey: 'offered_at',
                header: t('page.recruitment.offered_at'),
                meta: {
                    headerLabel: t('page.recruitment.offered_at'),
                    mobile: 'detail',
                    mobileLabel: t('page.recruitment.offered_at'),
                },
                cell: ({ row }) =>
                    formatDateTime(row.original.offered_at, {
                        fallback: '—',
                    }),
            },
            {
                accessorKey: 'responded_at',
                header: t('page.recruitment.responded_at'),
                meta: {
                    headerLabel: t('page.recruitment.responded_at'),
                    mobile: 'detail',
                    mobileLabel: t('page.recruitment.responded_at'),
                },
                cell: ({ row }) =>
                    formatDateTime(row.original.responded_at, {
                        fallback: '—',
                    }),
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
        <RecruitmentPageShell
            active="offers"
            title={t('page.recruitment.offers_title')}
            description={t('page.recruitment.offers_description')}
            action={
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
        >
            {list.isError ? (
                <RecruitmentQueryError
                    error={list.error}
                    onRetry={() => void list.refetch()}
                    isRetrying={list.isFetching}
                />
            ) : (
                <RecruitmentDataTable<JobOffer>
                    columns={columns}
                    rows={list.data?.data ?? []}
                    meta={list.data?.meta}
                    table={table}
                    isLoading={list.isLoading}
                    emptyState={t('page.recruitment.empty_offers')}
                    entityName={t('page.recruitment.offers_title')}
                />
            )}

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
        </RecruitmentPageShell>
    );
}
