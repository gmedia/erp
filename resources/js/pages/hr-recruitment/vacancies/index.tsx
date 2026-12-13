'use client';

import { useMutation } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageHeader } from '@/components/common/PageHeader';
import { paginationProps, useListTable } from '@/components/common/list-table';
import { VacancyStatusBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentQueryError } from '@/components/hr-recruitment/RecruitmentQueryError';
import { RecruitmentTabs } from '@/components/hr-recruitment/RecruitmentTabs';
import { VacancyFormDialog } from '@/components/hr-recruitment/VacancyFormDialog';
import {
    RECRUITMENT_ENDPOINTS,
    useInvalidateRecruitment,
    useRecruitmentList,
    useVacancyStatusMutation,
} from '@/components/hr-recruitment/api';
import type {
    JobVacancy,
    VacancyStatus,
} from '@/components/hr-recruitment/types';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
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

export default function RecruitmentVacanciesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);
    const invalidate = useInvalidateRecruitment();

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

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(RECRUITMENT_ENDPOINTS.vacancies, payload);
            } else {
                await axios.put(
                    `${RECRUITMENT_ENDPOINTS.vacancies}/${editing.ulid}`,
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
                meta: { headerLabel: t('page.recruitment.code') },
                cell: ({ row }) => (
                    <span className="font-medium">{row.original.code}</span>
                ),
            },
            {
                accessorKey: 'title',
                header: t('page.recruitment.title'),
                meta: { headerLabel: t('page.recruitment.title') },
            },
            {
                accessorKey: 'headcount',
                header: t('page.recruitment.headcount'),
                meta: { headerLabel: t('page.recruitment.headcount') },
                cell: ({ row }) => row.original.headcount ?? '—',
            },
            {
                id: 'applicants_count',
                header: t('page.recruitment.applicants_title'),
                meta: { headerLabel: t('page.recruitment.applicants_title') },
                cell: ({ row }) => row.original.applicants_count ?? 0,
            },
            {
                id: 'status',
                header: t('page.recruitment.status'),
                meta: { headerLabel: t('page.recruitment.status') },
                cell: ({ row }) => (
                    <VacancyStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'lifecycle',
                header: '',
                meta: { headerLabel: '' },
                enableSorting: false,
                cell: ({ row }) => {
                    if (!canEdit) {
                        return null;
                    }

                    return (
                        <div className="flex flex-wrap gap-1">
                            {ACTION_TARGETS[row.original.status].map(
                                (target) => (
                                    <Button
                                        key={target}
                                        variant="outline"
                                        size="sm"
                                        disabled={statusMutation.isPending}
                                        onClick={() =>
                                            runStatus(row.original, target)
                                        }
                                    >
                                        {t(
                                            ACTION_LABEL_KEY[
                                                target as keyof typeof ACTION_LABEL_KEY
                                            ],
                                        )}
                                    </Button>
                                ),
                            )}
                        </div>
                    );
                },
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
    }, [t, canEdit, runStatus, statusMutation.isPending]);

    const meta = list.data?.meta;

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.recruitment.vacancies_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.recruitment.vacancies_title')}
                    description={t('page.recruitment.vacancies_description')}
                    actions={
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
                />

                <RecruitmentTabs active="vacancies" />

                {list.isError ? (
                    <RecruitmentQueryError
                        error={list.error}
                        onRetry={() => void list.refetch()}
                        isRetrying={list.isFetching}
                    />
                ) : (
                    <DataTable<JobVacancy>
                        columns={columns}
                        data={list.data?.data ?? []}
                        pagination={paginationProps(meta)}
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
                        emptyState={t('page.recruitment.empty_vacancies')}
                        entityName={t('page.recruitment.vacancies_title')}
                    />
                )}
            </div>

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
        </AppLayout>
    );
}
