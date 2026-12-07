'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createAsyncSelectFilterField,
    createBranchFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import {
    PROJECTS_ENDPOINT,
    PROJECTS_QUERY_KEY,
    useProjectKpis,
} from '@/components/projects/project-api';
import {
    PROJECT_STATUS_OPTIONS,
    type ProjectItem,
} from '@/components/projects/project-types';
import { createProjectColumns } from '@/components/projects/ProjectColumns';
import { ProjectFormDialog } from '@/components/projects/ProjectFormDialog';
import { ProjectKpiRow } from '@/components/projects/ProjectKpiRow';
import { formatProjectAmount } from '@/components/projects/ProjectMoney';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import type { BreadcrumbItem } from '@/types';
import { useMemo } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Projects', titleKey: 'menu.projects', href: '#' },
    {
        title: 'Project List',
        titleKey: 'menu.projects_list',
        href: '/projects',
    },
];

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.projects.search_placeholder',
                fallback: 'Search project number or name...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'page.projects.column.status', fallback: 'Status' },
            [...PROJECT_STATUS_OPTIONS],
            { key: 'page.projects.all_statuses', fallback: 'All statuses' },
        ),
        createAsyncSelectFilterField(
            'customer_id',
            { key: 'page.projects.column.customer', fallback: 'Customer' },
            '/api/customers',
            {
                key: 'page.projects.all_customers',
                fallback: 'All customers',
            },
        ),
        createBranchFilterField(),
    ];
}

export default function ProjectsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('project.create');
    const canEdit = can('project.edit');
    const canDelete = can('project.delete');

    const crud = useCrudPage<ProjectItem, Record<string, unknown>>({
        entityName: 'Project',
        toastEntityName: t('page.projects.entity_name'),
        apiEndpoint: PROJECTS_ENDPOINT,
        queryKey: PROJECTS_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            status: '',
            customer_id: '',
            branch_id: '',
        },
        initialPagination: { page: 1, per_page: 15 },
    });
    const kpis = useProjectKpis();

    const columns = useMemo(
        () =>
            createProjectColumns({
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );
    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Projects"
            title={
                <LabelText
                    label={{ key: 'page.projects.title', fallback: 'Projects' }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.projects.description',
                        fallback:
                            'Customer projects with work breakdown, team rates, and billing milestones.',
                    }}
                />
            }
        >
            <ProjectKpiRow
                total={kpis.data?.total ?? 0}
                active={kpis.data?.active ?? 0}
                onHold={kpis.data?.onHold ?? 0}
                completed={kpis.data?.completed ?? 0}
                activeContractValue={formatProjectAmount(
                    kpis.data?.activeContractValue ?? 0,
                )}
            />

            <DataTable<ProjectItem>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={(next) =>
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName={t('page.projects.entity_name')}
                onAdd={canCreate ? crud.handleAdd : undefined}
            />

            <ProjectFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                isLoading={crud.isCreating || crud.isUpdating}
                onSubmit={crud.handleFormSubmit}
            />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && canDelete}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) => item.project_number}
                title={t('page.projects.delete_title')}
            />
        </FxPageShell>
    );
}
