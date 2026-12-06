'use client';

import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';

import { DataTablePage } from '@/components/common/DataTablePage';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import { LabelText } from '@/components/common/TranslatedText';
import { createCrmOpportunityColumns } from '@/components/crm/crm-columns';
import {
    CRM_OPPORTUNITY_STAGES,
    crmEnumLabel,
    type CrmOpportunity,
    type CrmOpportunityStage,
} from '@/components/crm/crm-helpers';
import { CrmActivityTimeline } from '@/components/crm/CrmActivityTimeline';
import {
    CrmOpportunityForm,
    toCrmOpportunityPayload,
    type CrmOpportunityFormValues,
} from '@/components/crm/CrmOpportunityForm';
import { CrmOpportunityKanban } from '@/components/crm/CrmOpportunityKanban';
import { CrmOpportunityQuotationDialog } from '@/components/crm/CrmOpportunityQuotationDialog';
import {
    CrmOpportunitySummaryCards,
    type CrmOpportunitySummary,
} from '@/components/crm/CrmOpportunitySummaryCards';
import { CrmOpportunityTransitionDialog } from '@/components/crm/CrmOpportunityTransitionDialog';
import { CrmPageShell } from '@/components/crm/CrmPageShell';
import { useCrmCrudMutations } from '@/components/crm/useCrmCrudMutations';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';

type CrmOpportunityListResponse = {
    data: CrmOpportunity[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

type SummaryResponse = { data: CrmOpportunitySummary };

type ViewMode = 'list' | 'kanban';

type TransitionTarget = {
    opportunity: CrmOpportunity;
    toStage: CrmOpportunityStage;
};

const OPPORTUNITIES_KEY = 'crm-opportunities';

const OPPORTUNITY_DEFAULT_COLUMN_VISIBILITY = {
    expected_close_date: false,
    currency: false,
};

const stageOptions = CRM_OPPORTUNITY_STAGES.map((value) => ({
    value,
    label: crmEnumLabel('stage', value),
}));

const statusOptions = ['open', 'won', 'lost'].map((value) => ({
    value,
    label: crmEnumLabel('opportunity_status', value),
}));

const PAGE_TITLE = {
    key: 'page.crm_opportunities.title',
    fallback: 'Opportunities',
};
const PAGE_DESCRIPTION = {
    key: 'page.crm_opportunities.description',
    fallback:
        'Follow deals from qualification to won or lost, then turn them into sales quotations.',
};
const PAGE_BREADCRUMBS = [
    { title: 'CRM', href: '#' },
    {
        title: 'Opportunities',
        titleKey: 'menu.crm_opportunity',
        href: '/crm-opportunities',
    },
];

export default function CrmOpportunitiesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [view, setView] = useState<ViewMode>('list');
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<CrmOpportunity | null>(null);
    const [deleting, setDeleting] = useState<CrmOpportunity | null>(null);
    const [quotationTarget, setQuotationTarget] =
        useState<CrmOpportunity | null>(null);
    const [timelineTarget, setTimelineTarget] = useState<CrmOpportunity | null>(
        null,
    );
    const [transition, setTransition] = useState<TransitionTarget | null>(null);

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters({
        initialFilters: { search: '', stage: '', status: '' },
    });

    const listQuery = useQuery<CrmOpportunityListResponse>({
        queryKey: [OPPORTUNITIES_KEY, 'list', pagination, filters],
        enabled: view === 'list',
        queryFn: async () => {
            const { data } = await axios.get('/api/crm-opportunities', {
                params: {
                    page: pagination.page,
                    per_page: pagination.per_page,
                    ...filters,
                },
            });

            return data;
        },
    });

    const kanbanQuery = useQuery<CrmOpportunityListResponse>({
        queryKey: [OPPORTUNITIES_KEY, 'kanban', filters.search, filters.status],
        enabled: view === 'kanban',
        queryFn: async () => {
            const { data } = await axios.get('/api/crm-opportunities', {
                params: {
                    per_page: 100,
                    search: filters.search,
                    status: filters.status,
                },
            });

            return data;
        },
    });

    const summaryQuery = useQuery<SummaryResponse>({
        queryKey: [OPPORTUNITIES_KEY, 'summary'],
        queryFn: async () => {
            const { data } = await axios.get('/api/crm-opportunities/summary');

            return data;
        },
    });

    const { saveMutation, deleteMutation } = useCrmCrudMutations<
        CrmOpportunityFormValues,
        CrmOpportunity
    >({
        endpoint: '/api/crm-opportunities',
        queryKey: OPPORTUNITIES_KEY,
        editing,
        buildPayload: toCrmOpportunityPayload,
        messages: {
            created: t('page.crm_opportunities.created_success'),
            updated: t('page.crm_opportunities.updated_success'),
            deleted: t('page.crm_opportunities.deleted_success'),
            saveFailed: t('page.crm_opportunities.save_failed'),
            deleteFailed: t('page.crm_opportunities.delete_failed'),
        },
        onSaved: () => {
            setFormOpen(false);
            setEditing(null);
        },
        onDeleted: () => setDeleting(null),
    });

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (item: CrmOpportunity) => {
        setEditing(item);
        setFormOpen(true);
    };

    const canCreate = can('crm_opportunity.create');
    const canEdit = can('crm_opportunity.edit');
    const canActivity = can('crm_activity');

    const columns = useMemo(
        () =>
            createCrmOpportunityColumns({
                canEdit: can('crm_opportunity.edit'),
                canDelete: can('crm_opportunity.delete'),
                canActivity,
                canQuotation:
                    can('crm_opportunity.convert') &&
                    can('sales_quotation.create'),
                onEdit: openEdit,
                onDelete: setDeleting,
                onActivity: setTimelineTarget,
                onQuotation: setQuotationTarget,
            }),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [can],
    );

    const filterFields = useMemo(
        () => [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                {
                    key: 'page.crm_opportunities.search_placeholder',
                    fallback: 'Search opportunity number or title...',
                },
            ),
            createSelectFilterField(
                'stage',
                { key: 'column.stage', fallback: 'Stage' },
                stageOptions,
                { key: 'filter_field.all_stages', fallback: 'All stages' },
            ),
            createSelectFilterField(
                'status',
                { key: 'column.status', fallback: 'Status' },
                statusOptions,
                { key: 'filter_field.all_statuses', fallback: 'All statuses' },
            ),
        ],
        [],
    );

    const header = (
        <>
            <CrmOpportunitySummaryCards summary={summaryQuery.data?.data} />
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Tabs
                    value={view}
                    onValueChange={(value) => setView(value as ViewMode)}
                >
                    <TabsList>
                        <TabsTrigger value="list">
                            <LabelText
                                label={{
                                    key: 'page.crm_opportunities.view_list',
                                    fallback: 'List',
                                }}
                            />
                        </TabsTrigger>
                        <TabsTrigger value="kanban">
                            <LabelText
                                label={{
                                    key: 'page.crm_opportunities.view_kanban',
                                    fallback: 'Kanban',
                                }}
                            />
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
                {canCreate && (
                    <Button onClick={openCreate}>
                        <LabelText
                            label={{
                                key: 'page.crm_opportunities.add',
                                fallback: 'Add Opportunity',
                            }}
                        />
                    </Button>
                )}
            </div>
        </>
    );

    const dialogs = (
        <>
            <CrmOpportunityForm
                open={formOpen}
                onOpenChange={(open) => {
                    setFormOpen(open);
                    if (!open) setEditing(null);
                }}
                entity={editing}
                onSubmit={(values) => saveMutation.mutate(values)}
                isLoading={saveMutation.isPending}
            />

            <DeleteConfirmationDialog<CrmOpportunity>
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                item={deleting}
                isLoading={deleteMutation.isPending}
                onConfirm={() => deleting && deleteMutation.mutate(deleting)}
                getDeleteMessage={(item) => item.title}
            />

            {quotationTarget && (
                <CrmOpportunityQuotationDialog
                    opportunity={quotationTarget}
                    open
                    onOpenChange={(open) => !open && setQuotationTarget(null)}
                />
            )}

            {transition && (
                <CrmOpportunityTransitionDialog
                    opportunity={transition.opportunity}
                    toStage={transition.toStage}
                    onOpenChange={(open) => !open && setTransition(null)}
                />
            )}

            {timelineTarget && (
                <CrmActivityTimeline
                    open
                    onOpenChange={(open) => !open && setTimelineTarget(null)}
                    subjectType="opportunity"
                    subjectUlid={timelineTarget.ulid}
                    subjectId={timelineTarget.id}
                    subjectTitle={timelineTarget.title}
                />
            )}
        </>
    );

    if (view === 'kanban') {
        return (
            <CrmPageShell
                title={PAGE_TITLE}
                description={PAGE_DESCRIPTION}
                breadcrumbs={PAGE_BREADCRUMBS}
            >
                {header}
                <div className="w-full min-w-0 overflow-x-auto">
                    <CrmOpportunityKanban
                        items={kanbanQuery.data?.data ?? []}
                        canEdit={canEdit}
                        canActivity={canActivity}
                        onTransition={(opportunity, toStage) =>
                            setTransition({ opportunity, toStage })
                        }
                        onActivity={setTimelineTarget}
                    />
                </div>
                {dialogs}
            </CrmPageShell>
        );
    }

    return (
        <>
            <DataTablePage<CrmOpportunity, Record<string, string>>
                title={PAGE_TITLE}
                description={PAGE_DESCRIPTION}
                breadcrumbs={PAGE_BREADCRUMBS}
                columns={columns}
                data={listQuery.data?.data ?? []}
                meta={
                    listQuery.data?.meta ?? {
                        current_page: 1,
                        per_page: pagination.per_page,
                        total: 0,
                        last_page: 1,
                    }
                }
                isLoading={listQuery.isLoading}
                filterValue={String(filters.search ?? '')}
                filters={filters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName="Opportunities"
                onPageChange={handlePageChange}
                onPageSizeChange={handlePageSizeChange}
                onSearchChange={handleSearchChange}
                onFilterChange={handleFilterChange}
                onResetFilters={resetFilters}
                defaultColumnVisibility={OPPORTUNITY_DEFAULT_COLUMN_VISIBILITY}
            >
                {header}
            </DataTablePage>
            {dialogs}
        </>
    );
}
