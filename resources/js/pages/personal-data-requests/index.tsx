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
import { personalDataRequestColumns } from '@/components/personal-data-requests/PersonalDataRequestColumns';
import { PersonalDataRequestDetailDialog } from '@/components/personal-data-requests/PersonalDataRequestDetailDialog';
import { PersonalDataRequestFormDialog } from '@/components/personal-data-requests/PersonalDataRequestFormDialog';
import {
    DEADLINE_STATES,
    PERSONAL_DATA_ENDPOINT,
    PERSONAL_DATA_QUERY_KEY,
    REQUEST_STATUSES,
    REQUEST_TYPES,
    SUBJECT_TYPES,
    type PersonalDataRequest,
} from '@/components/personal-data-requests/types';
import { usePersonalDataRequestMutations } from '@/components/personal-data-requests/usePersonalDataRequests';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';

const LIST_PARAMS = {
    type: 'type',
    subject_type: 'subject_type',
    status: 'status',
    deadline: 'deadline',
} as const;

const options = (prefix: string, values: readonly string[]) =>
    translatedOptions(
        `personal_data.${prefix}.`,
        values.map((value) => [value, value] as const),
    );

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'type',
        { key: 'personal_data.type_label', fallback: 'Request type' },
        options('type', REQUEST_TYPES),
        { key: 'personal_data.all_types', fallback: 'All types' },
    ),
    createSelectFilterField(
        'subject_type',
        { key: 'personal_data.subject_type_label', fallback: 'Person' },
        options('subject', SUBJECT_TYPES),
        { key: 'personal_data.all_subject_types', fallback: 'All people' },
    ),
    createSelectFilterField(
        'status',
        { key: 'personal_data.status_label', fallback: 'Status' },
        options('status', REQUEST_STATUSES),
        { key: 'personal_data.all_statuses', fallback: 'All statuses' },
    ),
    createSelectFilterField(
        'deadline',
        { key: 'personal_data.deadline_label', fallback: 'Deadline' },
        options('deadline', DEADLINE_STATES),
        { key: 'personal_data.all_deadlines', fallback: 'All deadlines' },
    ),
];

export default function PersonalDataRequestsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [formOpen, setFormOpen] = useState(false);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const { create } = usePersonalDataRequestMutations();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<PersonalDataRequest>({
            endpoint: PERSONAL_DATA_ENDPOINT,
            queryKey: PERSONAL_DATA_QUERY_KEY,
            params: LIST_PARAMS,
        });

    return (
        <>
            <Helmet>
                <title>{t('personal_data.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('personal_data.title'),
                        href: '/personal-data-requests',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('personal_data.title')}
                        description={t('personal_data.page_description')}
                    />
                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('personal_data.load_error')}
                        />
                    ) : null}
                    <DataTable<PersonalDataRequest>
                        columns={personalDataRequestColumns}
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
                            'personal_data.search_placeholder',
                        )}
                        onAdd={
                            can('personal_data_request.process')
                                ? () => setFormOpen(true)
                                : undefined
                        }
                        emptyState={t('personal_data.empty')}
                        getExtraActionItems={(request) => [
                            <DropdownMenuItem
                                key="view"
                                onClick={() => setDetailUlid(request.ulid)}
                            >
                                {t('personal_data.action.view')}
                            </DropdownMenuItem>,
                        ]}
                    />
                </div>
            </AppLayout>

            {formOpen ? (
                <PersonalDataRequestFormDialog
                    isSaving={create.isPending}
                    onClose={() => setFormOpen(false)}
                    onSubmit={(payload) => create.mutateAsync(payload)}
                />
            ) : null}

            {detailUlid ? (
                <PersonalDataRequestDetailDialog
                    key={detailUlid}
                    ulid={detailUlid}
                    onClose={() => setDetailUlid(null)}
                />
            ) : null}
        </>
    );
}
