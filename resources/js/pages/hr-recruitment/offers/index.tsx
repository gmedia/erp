'use client';

import type { ColumnDef } from '@tanstack/react-table';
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
import { RecruitmentListPage } from '@/components/hr-recruitment/RecruitmentListPage';
import type { JobOffer } from '@/components/hr-recruitment/types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    createActionsColumn,
    createCurrencyColumn,
    createCustomColumn,
    createTextColumn,
} from '@/utils/columns';
import { formatDateTime } from '@/utils/formatters';

type Translate = ReturnType<typeof useTranslation>['t'];

function createOfferColumns({
    t,
    canEdit,
    onEdit,
}: {
    t: Translate;
    canEdit: boolean;
    onEdit: (record: JobOffer) => void;
}): ColumnDef<JobOffer>[] {
    return [
        createTextColumn<JobOffer>({
            accessorKey: 'applicant',
            label: t('page.recruitment.applicant'),
            primary: true,
            enableSorting: false,
            mobile: 'title',
            getValue: (row) =>
                row.applicant?.name ?? `#${row.job_applicant_id}`,
            description: (row) => row.applicant?.vacancy?.title,
        }),
        createCurrencyColumn<JobOffer>({
            accessorKey: 'salary',
            label: t('page.recruitment.salary'),
            enableSorting: false,
            numeric: true,
            mobile: 'amount',
            className: 'text-right whitespace-nowrap tabular-nums',
        }),
        createCustomColumn<JobOffer>({
            id: 'status',
            label: t('page.recruitment.status'),
            mobile: 'badge',
            cell: (row) => <OfferStatusBadge status={row.status} />,
        }),
        createTextColumn<JobOffer>({
            accessorKey: 'offered_at',
            label: t('page.recruitment.offered_at'),
            enableSorting: false,
            mobile: 'detail',
            getValue: (row) =>
                formatDateTime(row.offered_at, { fallback: '—' }),
        }),
        createTextColumn<JobOffer>({
            accessorKey: 'responded_at',
            label: t('page.recruitment.responded_at'),
            enableSorting: false,
            mobile: 'detail',
            getValue: (row) =>
                formatDateTime(row.responded_at, { fallback: '—' }),
        }),
        createActionsColumn<JobOffer>({
            onEdit,
            canEdit: () => canEdit,
            canDelete: () => false,
        }),
    ];
}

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
        () =>
            createOfferColumns({
                t,
                canEdit,
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
            }),
        [t, canEdit],
    );

    return (
        <RecruitmentListPage<JobOffer>
            active="offers"
            title={t('page.recruitment.offers_title')}
            description={t('page.recruitment.offers_description')}
            addLabel={t('page.recruitment.add_offer')}
            canCreate={canCreate}
            onAdd={() => {
                setEditing(null);
                setDialogOpen(true);
            }}
            list={list}
            columns={columns}
            table={table}
            emptyState={t('page.recruitment.empty_offers')}
            entityName={t('page.recruitment.offers_title')}
        >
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
        </RecruitmentListPage>
    );
}
