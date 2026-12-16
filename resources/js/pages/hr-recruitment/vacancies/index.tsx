'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { useCallback, useMemo, useState } from 'react';
import { toast } from 'sonner';

import { useListTable } from '@/components/common/list-table';
import { VacancyStatusBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentListPage } from '@/components/hr-recruitment/RecruitmentListPage';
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
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    createActionsColumn,
    createCustomColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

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

type Translate = ReturnType<typeof useTranslation>['t'];

function createVacancyColumns({
    t,
    canEdit,
    onEdit,
}: {
    t: Translate;
    canEdit: boolean;
    onEdit: (record: JobVacancy) => void;
}): ColumnDef<JobVacancy>[] {
    return [
        createTextColumn<JobVacancy>({
            accessorKey: 'code',
            label: t('page.recruitment.code'),
            primary: true,
            enableSorting: false,
            mobile: 'title',
        }),
        createTextColumn<JobVacancy>({
            accessorKey: 'title',
            label: t('page.recruitment.title'),
            enableSorting: false,
            mobile: 'subtitle',
        }),
        createNumberColumn<JobVacancy>({
            accessorKey: 'headcount',
            label: t('page.recruitment.headcount'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
            fallback: '—',
        }),
        createNumberColumn<JobVacancy>({
            accessorKey: 'applicants_count',
            label: t('page.recruitment.applicants_title'),
            enableSorting: false,
            mobile: 'detail',
            className: 'text-right whitespace-nowrap tabular-nums',
            getValue: (row) => row.applicants_count ?? 0,
        }),
        createCustomColumn<JobVacancy>({
            id: 'status',
            label: t('page.recruitment.status'),
            mobile: 'badge',
            cell: (row) => <VacancyStatusBadge status={row.status} />,
        }),
        createActionsColumn<JobVacancy>({
            onEdit,
            canEdit: () => canEdit,
            canDelete: () => false,
        }),
    ];
}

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

    const columns = useMemo<ColumnDef<JobVacancy>[]>(
        () =>
            createVacancyColumns({
                t,
                canEdit,
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
            }),
        [t, canEdit],
    );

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

    return (
        <RecruitmentListPage<JobVacancy>
            active="vacancies"
            title={t('page.recruitment.vacancies_title')}
            description={t('page.recruitment.vacancies_description')}
            addLabel={t('page.recruitment.add_vacancy')}
            canCreate={canCreate}
            onAdd={() => {
                setEditing(null);
                setDialogOpen(true);
            }}
            list={list}
            columns={columns}
            table={table}
            emptyState={t('page.recruitment.empty_vacancies')}
            entityName={t('page.recruitment.vacancies_title')}
            getExtraActionItems={getExtraActionItems}
        >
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
        </RecruitmentListPage>
    );
}
