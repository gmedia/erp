'use client';

import {
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import { HrPayrollCrudTab } from '@/components/hr-payroll/HrPayrollCrudTab';
import { payrollRunColumns } from '@/components/hr-payroll/PayrollRunColumns';
import { PayrollRunDetailDialog } from '@/components/hr-payroll/PayrollRunDetailDialog';
import { PayrollRunForm } from '@/components/hr-payroll/PayrollRunForm';
import {
    canDeletePayrollRun,
    canEditPayrollRun,
} from '@/components/hr-payroll/payrollRunStatus';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { type PayrollRun, type PayrollRunFormData } from '@/types/hr-payroll';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const STATUS_FILTERS = [
    'draft',
    'calculated',
    'pending_approval',
    'approved',
    'rejected',
    'posted',
    'paid',
    'reversed',
    'cancelled',
];
const RUN_TYPE_FILTERS = ['regular', 'thr', 'bonus', 'off_cycle'];

// Tanggal hitung dan jumlah karyawan disembunyikan di desktop agar kolom nominal tidak terpotong;
// keduanya tetap dapat dinyalakan lewat menu Kolom.
const DEFAULT_COLUMN_VISIBILITY = {
    calculated_at: false,
    employee_count: false,
};

export default function HrPayrollRunsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('hr_payroll.create');
    const canEdit = can('hr_payroll.edit');
    const canDelete = can('hr_payroll.delete');
    const pageTitle = t('page.hr_payroll_runs.title');
    const [detailUlid, setDetailUlid] = useState<string | null>(null);

    const crud = useCrudPage<PayrollRun, PayrollRunFormData>({
        entityName: 'Payroll Run',
        toastEntityName: pageTitle,
        apiEndpoint: '/api/payroll-runs',
        queryKey: ['payroll-runs'],
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '', run_type: '' },
        initialPagination: { page: 1, per_page: 15 },
        getDeleteMessage: (item) =>
            t('page.hr_payroll_runs.delete_message', {
                number: item.document_number,
            }),
    });

    const columns = useMemo(
        () =>
            payrollRunColumns({
                onView: (item) => setDetailUlid(item.ulid),
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: 'page.hr_payroll_runs.search_placeholder',
            fallback: 'Search document number...',
        }),
        createSelectFilterField(
            'status',
            { key: 'filter_field.status', fallback: 'Status' },
            STATUS_FILTERS.map((value) => ({
                value,
                label: { key: `status.${value}`, fallback: value },
            })),
            { key: 'filter_field.all_statuses', fallback: 'All Statuses' },
        ),
        createSelectFilterField(
            'run_type',
            { key: 'column.run_type', fallback: 'Run Type' },
            RUN_TYPE_FILTERS.map((value) => ({
                value,
                label: {
                    key: `form_fields.payroll_runs.type_${value}`,
                    fallback: value,
                },
            })),
            { key: 'filter.all_types', fallback: 'All types' },
        ),
    ];

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/hr/payroll-runs' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.hr_payroll_runs.description')}
                    />
                    <HrPayrollCrudTab<PayrollRun, PayrollRunFormData>
                        crud={crud}
                        columns={columns}
                        filterFields={filterFields}
                        entityName={pageTitle}
                        onAdd={canCreate ? crud.handleAdd : undefined}
                        onView={(item) => setDetailUlid(item.ulid)}
                        onEdit={canEdit ? crud.handleEdit : undefined}
                        onDelete={canDelete ? crud.handleDelete : undefined}
                        canEditRow={canEditPayrollRun}
                        canDeleteRow={canDeletePayrollRun}
                        defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                        form={
                            <PayrollRunForm
                                open={crud.isFormOpen}
                                onOpenChange={crud.handleFormClose}
                                entity={crud.selectedItem}
                                onSubmit={crud.handleFormSubmit}
                                isLoading={crud.isCreating || crud.isUpdating}
                            />
                        }
                    >
                        {detailUlid !== null && (
                            <PayrollRunDetailDialog
                                runUlid={detailUlid}
                                onClose={() => setDetailUlid(null)}
                            />
                        )}
                    </HrPayrollCrudTab>
                </div>
            </AppLayout>
        </>
    );
}
