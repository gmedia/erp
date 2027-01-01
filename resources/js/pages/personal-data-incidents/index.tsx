'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { personalDataIncidentColumns } from '@/components/personal-data-incidents/PersonalDataIncidentColumns';
import { PersonalDataIncidentDetailDialog } from '@/components/personal-data-incidents/PersonalDataIncidentDetailDialog';
import { PersonalDataIncidentFormDialog } from '@/components/personal-data-incidents/PersonalDataIncidentFormDialog';
import {
    INCIDENT_DEADLINE_STATES,
    INCIDENT_SEVERITIES,
    INCIDENT_STATUSES,
    PERSONAL_DATA_INCIDENTS_ENDPOINT,
    PERSONAL_DATA_INCIDENTS_QUERY_KEY,
    type PersonalDataIncident,
} from '@/components/personal-data-incidents/types';
import { usePersonalDataIncidentMutations } from '@/components/personal-data-incidents/usePersonalDataIncidents';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';

const LIST_PARAMS = {
    severity: 'severity',
    status: 'status',
    deadline: 'deadline',
} as const;

const options = (prefix: string, values: readonly string[]) =>
    translatedOptions(
        `personal_data_incident.${prefix}.`,
        values.map((value) => [value, value] as const),
    );

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'severity',
        {
            key: 'personal_data_incident.list.severity',
            fallback: 'Severity',
        },
        options('severity', INCIDENT_SEVERITIES),
        {
            key: 'personal_data_incident.all_severities',
            fallback: 'All severities',
        },
    ),
    createSelectFilterField(
        'status',
        {
            key: 'personal_data_incident.list.status',
            fallback: 'Status',
        },
        options('status', INCIDENT_STATUSES),
        {
            key: 'personal_data_incident.all_statuses',
            fallback: 'All statuses',
        },
    ),
    createSelectFilterField(
        'deadline',
        {
            key: 'personal_data_incident.deadline.label',
            fallback: '72h deadline',
        },
        options('deadline', INCIDENT_DEADLINE_STATES),
        {
            key: 'personal_data_incident.all_deadlines',
            fallback: 'All deadlines',
        },
    ),
];

export default function PersonalDataIncidentsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [formOpen, setFormOpen] = useState(false);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const { create } = usePersonalDataIncidentMutations();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<PersonalDataIncident>({
            endpoint: PERSONAL_DATA_INCIDENTS_ENDPOINT,
            queryKey: PERSONAL_DATA_INCIDENTS_QUERY_KEY,
            params: LIST_PARAMS,
        });

    return (
        <>
            <Helmet>
                <title>{t('personal_data_incident.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('personal_data_incident.title'),
                        href: '/personal-data-incidents',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('personal_data_incident.title')}
                        description={t(
                            'personal_data_incident.page_description',
                        )}
                    />
                    <PageBanner
                        tone="warning"
                        title={t('personal_data_incident.disclaimer_title')}
                    >
                        {t('personal_data_incident.disclaimer_body')}
                    </PageBanner>
                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('personal_data_incident.load_error')}
                        />
                    ) : null}
                    <DataTable<PersonalDataIncident>
                        columns={personalDataIncidentColumns}
                        data={rows}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={filters}
                        onFilterChange={applyFilters}
                        onResetFilters={reset}
                        filterFields={FILTER_FIELDS}
                        searchPlaceholder={t(
                            'personal_data_incident.search_placeholder',
                        )}
                        onAdd={
                            can('personal_data_incident.create')
                                ? () => setFormOpen(true)
                                : undefined
                        }
                        emptyState={t('personal_data_incident.empty')}
                        getExtraActionItems={(incident) => [
                            <DropdownMenuItem
                                key="view"
                                onClick={() => setDetailUlid(incident.ulid)}
                            >
                                {t('personal_data_incident.action.view')}
                            </DropdownMenuItem>,
                        ]}
                    />
                </div>
            </AppLayout>

            {formOpen ? (
                <PersonalDataIncidentFormDialog
                    isSaving={create.isPending}
                    onClose={() => setFormOpen(false)}
                    onSubmit={(payload) => create.mutateAsync(payload)}
                />
            ) : null}

            {detailUlid ? (
                <PersonalDataIncidentDetailDialog
                    key={detailUlid}
                    ulid={detailUlid}
                    onClose={() => setDetailUlid(null)}
                />
            ) : null}
        </>
    );
}
