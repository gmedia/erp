'use client';

import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { employeeSalaryColumns } from '@/components/hr-payroll/EmployeeSalaryColumns';
import { EmployeeSalaryForm } from '@/components/hr-payroll/EmployeeSalaryForm';
import { HrPayrollCrudTab } from '@/components/hr-payroll/HrPayrollCrudTab';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type EmployeeSalaryComponent,
    type EmployeeSalaryComponentFormData,
} from '@/types/hr-payroll';
import { useMemo } from 'react';

export function EmployeeSalaryTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('hr_payroll.edit');

    const crud = useCrudPage<
        EmployeeSalaryComponent,
        EmployeeSalaryComponentFormData
    >({
        entityName: 'Employee Salary Component',
        toastEntityName: t('page.hr_payroll_settings.tab_salaries'),
        apiEndpoint: '/api/employee-salary-components',
        queryKey: ['employee-salary-components'],
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        initialPagination: { page: 1, per_page: 15 },
        getDeleteMessage: (item) =>
            t('page.hr_payroll_settings.delete_salary_message', {
                name: item.employee?.name ?? '',
            }),
    });

    const columns = useMemo(
        () =>
            employeeSalaryColumns({
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canEdit ? crud.handleDelete : undefined,
            }),
        [canEdit, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = createSimpleEntityFilterFields({
        key: 'page.hr_payroll_settings.search_salary',
        fallback: 'Search employee or component...',
    });

    return (
        <HrPayrollCrudTab<
            EmployeeSalaryComponent,
            EmployeeSalaryComponentFormData
        >
            crud={crud}
            columns={columns}
            filterFields={filterFields}
            entityName={t('page.hr_payroll_settings.tab_salaries')}
            onAdd={canEdit ? crud.handleAdd : undefined}
            onEdit={canEdit ? crud.handleEdit : undefined}
            onDelete={canEdit ? crud.handleDelete : undefined}
            form={
                <EmployeeSalaryForm
                    open={crud.isFormOpen}
                    onOpenChange={crud.handleFormClose}
                    entity={crud.selectedItem}
                    onSubmit={crud.handleFormSubmit}
                    isLoading={crud.isCreating || crud.isUpdating}
                />
            }
        />
    );
}
