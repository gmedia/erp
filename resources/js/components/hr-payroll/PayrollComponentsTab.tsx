'use client';

import {
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { HrPayrollCrudTab } from '@/components/hr-payroll/HrPayrollCrudTab';
import { payrollComponentColumns } from '@/components/hr-payroll/PayrollComponentColumns';
import { PayrollComponentForm } from '@/components/hr-payroll/PayrollComponentForm';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type PayrollComponent,
    type PayrollComponentFormData,
} from '@/types/hr-payroll';
import { useMemo } from 'react';

const TYPE_FILTERS = ['earning', 'deduction', 'benefit_in_kind'];

export function PayrollComponentsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('hr_payroll.edit');

    const crud = useCrudPage<PayrollComponent, PayrollComponentFormData>({
        entityName: 'Payroll Component',
        toastEntityName: t('page.hr_payroll_settings.tab_components'),
        apiEndpoint: '/api/payroll-components',
        queryKey: ['payroll-components'],
        identifierKey: 'ulid',
        initialFilters: { search: '', type: '' },
        initialPagination: { page: 1, per_page: 15 },
        getDeleteMessage: (item) =>
            t('page.hr_payroll_settings.delete_component_message', {
                name: item.name,
            }),
    });

    const columns = useMemo(
        () =>
            payrollComponentColumns({
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canEdit ? crud.handleDelete : undefined,
            }),
        [canEdit, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: 'page.hr_payroll_settings.search_component',
            fallback: 'Search code or name...',
        }),
        createSelectFilterField(
            'type',
            { key: 'column.type', fallback: 'Type' },
            TYPE_FILTERS.map((value) => ({
                value,
                label: {
                    key: `form_fields.payroll_components.type_${value}`,
                    fallback: value,
                },
            })),
            { key: 'filter.all_types', fallback: 'All types' },
        ),
    ];

    return (
        <HrPayrollCrudTab<PayrollComponent, PayrollComponentFormData>
            crud={crud}
            columns={columns}
            filterFields={filterFields}
            entityName={t('page.hr_payroll_settings.tab_components')}
            onAdd={canEdit ? crud.handleAdd : undefined}
            onEdit={canEdit ? crud.handleEdit : undefined}
            onDelete={canEdit ? crud.handleDelete : undefined}
            form={
                <PayrollComponentForm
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
