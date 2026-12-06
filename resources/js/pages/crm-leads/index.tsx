'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useMemo, useState } from 'react';

import { DataTablePage } from '@/components/common/DataTablePage';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import { LabelText } from '@/components/common/TranslatedText';
import { createCrmLeadColumns } from '@/components/crm/crm-columns';
import {
    CRM_LEAD_SOURCES,
    CRM_LEAD_STATUSES,
    crmEnumLabel,
    type CrmLead,
} from '@/components/crm/crm-helpers';
import { CrmActivityTimeline } from '@/components/crm/CrmActivityTimeline';
import { CrmLeadConvertDialog } from '@/components/crm/CrmLeadConvertDialog';
import {
    CrmLeadForm,
    type CrmLeadFormValues,
    toCrmLeadPayload,
} from '@/components/crm/CrmLeadForm';
import { useCrmCrudMutations } from '@/components/crm/useCrmCrudMutations';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';

type CrmLeadListResponse = {
    data: CrmLead[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

const LEADS_KEY = 'crm-leads';

const LEAD_DEFAULT_COLUMN_VISIBILITY = {
    created_at: false,
    currency: false,
};

export default function CrmLeadsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<CrmLead | null>(null);
    const [deleting, setDeleting] = useState<CrmLead | null>(null);
    const [converting, setConverting] = useState<CrmLead | null>(null);
    const [timelineLead, setTimelineLead] = useState<CrmLead | null>(null);

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters({
        initialFilters: { search: '', status: '', source: '' },
    });

    const { data: response, isLoading } = useQuery<CrmLeadListResponse>({
        queryKey: [LEADS_KEY, pagination, filters],
        queryFn: async () => {
            const { data } = await axios.get('/api/crm-leads', {
                params: {
                    page: pagination.page,
                    per_page: pagination.per_page,
                    ...filters,
                },
            });

            return data;
        },
    });

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: [LEADS_KEY] });

    const { saveMutation, deleteMutation } = useCrmCrudMutations<
        CrmLeadFormValues,
        CrmLead
    >({
        endpoint: '/api/crm-leads',
        queryKey: LEADS_KEY,
        editing,
        buildPayload: toCrmLeadPayload,
        messages: {
            created: t('page.crm_leads.created_success'),
            updated: t('page.crm_leads.updated_success'),
            deleted: t('page.crm_leads.deleted_success'),
            saveFailed: t('page.crm_leads.save_failed'),
            deleteFailed: t('page.crm_leads.delete_failed'),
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

    const openEdit = (lead: CrmLead) => {
        setEditing(lead);
        setFormOpen(true);
    };

    const columns = useMemo(
        () =>
            createCrmLeadColumns({
                canEdit: can('crm_lead.edit'),
                canDelete: can('crm_lead.delete'),
                canConvert: can('crm_lead.convert'),
                canActivity: can('crm_activity'),
                onEdit: openEdit,
                onDelete: setDeleting,
                onConvert: setConverting,
                onActivity: setTimelineLead,
            }),
        [can],
    );

    const filterFields = useMemo(
        () => [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                {
                    key: 'page.crm_leads.search_placeholder',
                    fallback: 'Search lead number, company, contact...',
                },
            ),
            createSelectFilterField(
                'status',
                { key: 'column.status', fallback: 'Status' },
                CRM_LEAD_STATUSES.map((value) => ({
                    value,
                    label: crmEnumLabel('lead_status', value),
                })),
                { key: 'filter_field.all_statuses', fallback: 'All statuses' },
            ),
            createSelectFilterField(
                'source',
                { key: 'column.source', fallback: 'Source' },
                CRM_LEAD_SOURCES.map((value) => ({
                    value,
                    label: crmEnumLabel('lead_source', value),
                })),
                { key: 'filter_field.all_sources', fallback: 'All sources' },
            ),
        ],
        [],
    );

    const canCreate = can('crm_lead.create');

    return (
        <>
            <DataTablePage<CrmLead, Record<string, string>>
                title={{ key: 'page.crm_leads.title', fallback: 'Leads' }}
                description={{
                    key: 'page.crm_leads.description',
                    fallback:
                        'Track prospects before they become customers and opportunities.',
                }}
                breadcrumbs={[
                    { title: 'CRM', href: '#' },
                    {
                        title: 'Leads',
                        titleKey: 'menu.crm_lead',
                        href: '/crm-leads',
                    },
                ]}
                columns={columns}
                data={response?.data ?? []}
                meta={
                    response?.meta ?? {
                        current_page: 1,
                        per_page: pagination.per_page,
                        total: 0,
                        last_page: 1,
                    }
                }
                isLoading={isLoading}
                filterValue={String(filters.search ?? '')}
                filters={filters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName="Leads"
                onPageChange={handlePageChange}
                onPageSizeChange={handlePageSizeChange}
                onSearchChange={handleSearchChange}
                onFilterChange={handleFilterChange}
                onResetFilters={resetFilters}
                defaultColumnVisibility={LEAD_DEFAULT_COLUMN_VISIBILITY}
            >
                {canCreate && (
                    <div className="flex justify-end">
                        <Button onClick={openCreate}>
                            <LabelText
                                label={{
                                    key: 'page.crm_leads.add',
                                    fallback: 'Add Lead',
                                }}
                            />
                        </Button>
                    </div>
                )}
            </DataTablePage>

            <CrmLeadForm
                open={formOpen}
                onOpenChange={(open) => {
                    setFormOpen(open);
                    if (!open) setEditing(null);
                }}
                entity={editing}
                onSubmit={(values) => saveMutation.mutate(values)}
                isLoading={saveMutation.isPending}
            />

            <DeleteConfirmationDialog<CrmLead>
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                item={deleting}
                isLoading={deleteMutation.isPending}
                onConfirm={() => deleting && deleteMutation.mutate(deleting)}
                getDeleteMessage={(lead) => lead.company_name}
            />

            {converting && (
                <CrmLeadConvertDialog
                    lead={converting}
                    open={converting !== null}
                    onOpenChange={(open) => !open && setConverting(null)}
                    onConverted={refresh}
                />
            )}

            {timelineLead && (
                <CrmActivityTimeline
                    open={timelineLead !== null}
                    onOpenChange={(open) => !open && setTimelineLead(null)}
                    subjectType="lead"
                    subjectUlid={timelineLead.ulid}
                    subjectId={timelineLead.id}
                    subjectTitle={timelineLead.company_name}
                />
            )}
        </>
    );
}
