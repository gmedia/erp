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
