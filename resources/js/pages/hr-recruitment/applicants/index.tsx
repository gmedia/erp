'use client';

import { useMutation } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTable } from '@/components/common/DataTableCore';
import { paginationProps, useListTable } from '@/components/common/list-table';
import { PageHeader } from '@/components/common/PageHeader';
import {
    RECRUITMENT_ENDPOINTS,
    useApplicantStageMutation,
    useConvertApplicantMutation,
    useInvalidateRecruitment,
    useRecruitmentList,
} from '@/components/hr-recruitment/api';
import { ApplicantDetailDialog } from '@/components/hr-recruitment/ApplicantDetailDialog';
import { ApplicantFormDialog } from '@/components/hr-recruitment/ApplicantFormDialog';
import { PipelineBoard } from '@/components/hr-recruitment/PipelineBoard';
import { StageBadge } from '@/components/hr-recruitment/RecruitmentBadges';
import { RecruitmentQueryError } from '@/components/hr-recruitment/RecruitmentQueryError';
import { RecruitmentTabs } from '@/components/hr-recruitment/RecruitmentTabs';
import {
    APPLICANT_STAGES,
    type ApplicantStage,
    type JobApplicant,
    type JobVacancy,
} from '@/components/hr-recruitment/types';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

const BOARD_LIMIT = 100;

export default function RecruitmentApplicantsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(25);
    const invalidate = useInvalidateRecruitment();

    const [vacancyId, setVacancyId] = useState('');
    const [stage, setStage] = useState('');
    const [view, setView] = useState<'list' | 'board'>('list');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<JobApplicant | null>(null);
    const [selected, setSelected] = useState<JobApplicant | null>(null);
    const [convertOpen, setConvertOpen] = useState(false);

    const list = useRecruitmentList<JobApplicant>(
        RECRUITMENT_ENDPOINTS.applicants,
        'applicants',
        {
            page: view === 'list' ? table.page : 1,
            perPage: view === 'list' ? table.perPage : BOARD_LIMIT,
            search: table.search,
            stage,
            jobVacancyId: vacancyId,
        },
    );

    const stageMutation = useApplicantStageMutation();
    const convertMutation = useConvertApplicantMutation();

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(RECRUITMENT_ENDPOINTS.applicants, payload);
            } else {
                await axios.put(
                    `${RECRUITMENT_ENDPOINTS.applicants}/${editing.ulid}`,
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

    const moveApplicant = useCallback(
        (applicant: JobApplicant, target: ApplicantStage) => {
            stageMutation.mutate(
                { ulid: applicant.ulid, stage: target },
                {
                    onSuccess: (updated) => {
                        toast.success(
                            t('page.recruitment.stage_changed', {
                                stage: t(
                                    `page.recruitment.stage_${updated.stage}`,
                                ),
                            }),
                        );
                        setSelected(updated);
                    },
                    onError: (error) =>
                        toast.error(parseApiError(error).message),
                },
            );
        },
        [stageMutation, t],
    );

    const confirmConvert = () => {
        if (selected === null) {
            return;
        }

        convertMutation.mutate(selected.ulid, {
            onSuccess: (response) => {
                toast.success(t('page.recruitment.convert_done'));
                setConvertOpen(false);
                setSelected(response.data);
            },
            onError: (error) => {
                setConvertOpen(false);
                toast.error(parseApiError(error).message);
            },
        });
    };

    const canCreate = can('recruitment.applicant.create');
    const canEdit = can('recruitment.applicant.edit');
    const busy = stageMutation.isPending || convertMutation.isPending;

    const columns = useMemo<ColumnDef<JobApplicant>[]>(
        () => [
            {
                accessorKey: 'name',
                header: t('page.recruitment.name'),
                meta: { headerLabel: t('page.recruitment.name') },
                cell: ({ row }) => (
                    <Button
                        type="button"
                        variant="link"
                        className="h-auto justify-start p-0 text-left font-medium"
                        onClick={() => setSelected(row.original)}
                    >
                        {row.original.name}
                    </Button>
                ),
            },
            {
                accessorKey: 'email',
                header: t('page.recruitment.email'),
                meta: { headerLabel: t('page.recruitment.email') },
            },
            {
                id: 'stage',
                header: t('page.recruitment.stage'),
                meta: { headerLabel: t('page.recruitment.stage') },
                cell: ({ row }) => <StageBadge stage={row.original.stage} />,
            },
            {
                id: 'has_resume',
                header: t('page.recruitment.resume'),
                meta: { headerLabel: t('page.recruitment.resume') },
                cell: ({ row }) =>
                    row.original.has_resume
                        ? t('page.recruitment.has_resume')
                        : t('page.recruitment.no_resume'),
            },
            createActionsColumn<JobApplicant>({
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

    const meta = list.data?.meta;
    const boardTruncated =
        view === 'board' && meta !== undefined && meta.total > BOARD_LIMIT;

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.recruitment.applicants_title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.recruitment.applicants_title')}
                    description={t('page.recruitment.applicants_description')}
                    actions={
                        <Button
                            onClick={() => {
                                setEditing(null);
                                setDialogOpen(true);
                            }}
                            disabled={!canCreate}
                        >
                            <Plus className="size-3.5" />
                            {t('page.recruitment.add_applicant')}
                        </Button>
                    }
                />

                <RecruitmentTabs active="applicants" />

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div className="sm:w-72">
                        <AsyncSelect
                            value={vacancyId}
                            onValueChange={(value) => {
                                setVacancyId(value);
                                table.setPage(1);
                            }}
                            url={RECRUITMENT_ENDPOINTS.vacancies}
                            placeholder={t('page.recruitment.all_vacancies')}
                            labelFn={(item: JobVacancy) =>
                                `${item.code} - ${item.title}`
                            }
                        />
                    </div>

                    <Select
                        value={stage || 'all'}
                        onValueChange={(value) =>
                            setStage(value === 'all' ? '' : value)
                        }
                    >
                        <SelectTrigger className="sm:w-56">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('page.recruitment.all_stages')}
                            </SelectItem>
                            {APPLICANT_STAGES.map((item) => (
                                <SelectItem key={item} value={item}>
                                    {t(`page.recruitment.stage_${item}`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Button
                        variant="outline"
                        onClick={() =>
                            setView(view === 'list' ? 'board' : 'list')
                        }
                        disabled={vacancyId === ''}
                    >
                        {t('page.recruitment.tab_board')}
                    </Button>
                </div>

                {list.isError ? (
                    <RecruitmentQueryError
                        error={list.error}
                        onRetry={() => void list.refetch()}
                        isRetrying={list.isFetching}
                    />
                ) : view === 'board' && vacancyId !== '' ? (
                    <div className="space-y-3">
                        {boardTruncated && (
                            <p className="text-sm text-muted-foreground">
                                {t('page.recruitment.board_limit_note')}
                            </p>
                        )}
                        <PipelineBoard
                            applicants={list.data?.data ?? []}
                            canEdit={canEdit}
                            isBusy={busy}
                            onOpen={setSelected}
                            onTransition={moveApplicant}
                        />
                    </div>
                ) : (
                    <DataTable<JobApplicant>
                        columns={columns}
                        data={list.data?.data ?? []}
                        pagination={paginationProps(meta)}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        filterValue={table.search}
                        filters={{}}
                        onFilterChange={() => undefined}
                        onResetFilters={() => {
                            table.resetSearch();
                            setStage('');
                            setVacancyId('');
                        }}
                        isLoading={list.isLoading}
                        searchPlaceholder={t(
                            'page.recruitment.search_placeholder',
                        )}
                        emptyState={t('page.recruitment.empty_applicants')}
                        entityName={t('page.recruitment.applicants_title')}
                    />
                )}
            </div>

            {dialogOpen && (
                <ApplicantFormDialog
                    record={editing}
                    defaultVacancyId={vacancyId}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            )}

            {selected !== null && (
                <ApplicantDetailDialog
                    applicant={selected}
                    canEdit={canEdit}
                    isBusy={busy}
                    onClose={() => setSelected(null)}
                    onTransition={(target) => moveApplicant(selected, target)}
                    convertOpen={convertOpen}
                    onConvertOpenChange={setConvertOpen}
                    onConfirmConvert={confirmConvert}
                />
            )}
        </AppLayout>
    );
}
