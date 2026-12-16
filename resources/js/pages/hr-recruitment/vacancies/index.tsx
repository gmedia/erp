'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { toast } from 'sonner';

import { useListTable } from '@/components/common/list-table';
import { VacancyStatusBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentDataTable } from '@/components/hr-recruitment/RecruitmentDataTable';
import { RecruitmentPageShell } from '@/components/hr-recruitment/RecruitmentPageShell';
import { RecruitmentQueryError } from '@/components/hr-recruitment/RecruitmentQueryError';
import { VacancyFormDialog } from '@/components/hr-recruitment/VacancyFormDialog';
import {
    RECRUITMENT_ENDPOINTS,
    useRecruitmentList,
    useRecruitmentSaveMutation,
    useVacancyStatusMutation,
} from '@/components/hr-recruitment/api';
import type {
    JobVacancy,
    VacancyStatus,
} from '@/components/hr-recruitment/types';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumber } from '@/utils/formatters';

const ACTION_TARGETS: Record<VacancyStatus, VacancyStatus[]> = {
    draft: ['open', 'cancelled'],
    open: ['closed', 'cancelled'],
    closed: [],
    cancelled: [],
};

const ACTION_LABEL_KEY = {
    open: 'page.recruitment.open_vacancy',
    closed: 'page.recruitment.close_vacancy',
    cancelled: 'page.recruitment.cancel_vacancy',
} as const satisfies Partial<Record<VacancyStatus, string>>;

export default function RecruitmentVacanciesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);

    const list = useRecruitmentList<JobVacancy>(
        RECRUITMENT_ENDPOINTS.vacancies,
        'vacancies',
        {
            page: table.page,
            perPage: table.perPage,
            search: table.search,
        },
    );

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<JobVacancy | null>(null);

    const statusMutation = useVacancyStatusMutation();

    const saveMutation = useRecruitmentSaveMutation(
        RECRUITMENT_ENDPOINTS.vacancies,
        editing,
        () => {
            toast.success(t('page.recruitment.saved'));
            setDialogOpen(false);
            setEditing(null);
        },
    );

    const runStatus = useCallback(
        (record: JobVacancy, status: VacancyStatus) => {
            statusMutation.mutate(
                { ulid: record.ulid, status },
                {
                    onSuccess: () =>
                        toast.success(
                            t('page.recruitment.vacancy_status_changed'),
                        ),
                    onError: (error) =>
                        toast.error(parseApiError(error).message),
                },
            );
        },
        [statusMutation, t],
    );

    const canCreate = can('recruitment.vacancy.create');
    const canEdit = can('recruitment.vacancy.edit');

    const columns = useMemo<ColumnDef<JobVacancy>[]>(() => {
        const base: ColumnDef<JobVacancy>[] = [
            {
                accessorKey: 'code',
                header: t('page.recruitment.code'),
                meta: {
                    headerLabel: t('page.recruitment.code'),
                    mobile: 'title',
                    mobileLabel: t('page.recruitment.code'),
                },
                cell: ({ row }) => (
                    <span className="font-medium">{row.original.code}</span>
                ),
            },
            {
                accessorKey: 'title',
                header: t('page.recruitment.title'),
                meta: {
                    headerLabel: t('page.recruitment.title'),
                    mobile: 'subtitle',
                    mobileLabel: t('page.recruitment.title'),
                },
            },
            {
                accessorKey: 'headcount',
                header: () => (
                    <div className="text-right">
                        {t('page.recruitment.headcount')}
                    </div>
                ),
                meta: {
                    headerLabel: t('page.recruitment.headcount'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.recruitment.headcount'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {row.original.headcount === null ||
                        row.original.headcount === undefined
                            ? '—'
                            : formatNumber(row.original.headcount)}
                    </div>
                ),
            },
            {
                id: 'applicants_count',
                header: () => (
                    <div className="text-right">
                        {t('page.recruitment.applicants_title')}
                    </div>
                ),
                meta: {
                    headerLabel: t('page.recruitment.applicants_title'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.recruitment.applicants_title'),
                },
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.applicants_count ?? 0)}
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
                    <VacancyStatusBadge status={row.original.status} />
                ),
            },
        ];

        base.push(
            createActionsColumn<JobVacancy>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                canEdit: () => canEdit,
                canDelete: () => false,
            }),
        );

        return base;
    }, [t, canEdit]);

    const getExtraActionItems = useCallback(
        (record: JobVacancy) => {
            if (!canEdit) {
                return [];
            }

            return ACTION_TARGETS[record.status].map((target) => (
                <DropdownMenuItem
                    key={target}
                    disabled={statusMutation.isPending}
                    onClick={() => runStatus(record, target)}
                >
                    {t(
                        ACTION_LABEL_KEY[
                            target as keyof typeof ACTION_LABEL_KEY
                        ],
                    )}
                </DropdownMenuItem>
            ));
        },
        [canEdit, runStatus, statusMutation.isPending, t],
    );

    const meta = list.data?.meta;

    return (
        <RecruitmentPageShell
            active="vacancies"
            title={t('page.recruitment.vacancies_title')}
            description={t('page.recruitment.vacancies_description')}
            action={
                <Button
                    onClick={() => {
                        setEditing(null);
                        setDialogOpen(true);
                    }}
                    disabled={!canCreate}
                >
                    <Plus className="size-3.5" />
                    {t('page.recruitment.add_vacancy')}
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
                <RecruitmentDataTable<JobVacancy>
                    columns={columns}
                    rows={list.data?.data ?? []}
                    meta={meta}
                    table={table}
                    isLoading={list.isLoading}
                    emptyState={t('page.recruitment.empty_vacancies')}
                    entityName={t('page.recruitment.vacancies_title')}
                    getExtraActionItems={getExtraActionItems}
                />
            )}

            {dialogOpen && (
                <VacancyFormDialog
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
