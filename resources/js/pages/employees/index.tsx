'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { employeeConfig } from '@/utils/entityConfigs';

function EmployeeImportAction() {
    const { t } = useTranslation();

    return (
        <ImportDialog
            permission="employee.create"
            title={t('page.employees.import_title')}
            importRoute="/api/employees/import"
            structureCheck={{
                route: '/api/employees/import/structure-check',
            }}
            templateHeaders={[
                'employee_id',
                'name',
                'email',
                'phone',
                'department',
                'position',
                'branch',
                'salary',
                'hire_date',
                'employment_status',
                'termination_date',
            ]}
        />
    );
}

const config = {
    ...employeeConfig,
    defaultColumnVisibility: {
        'employments.branch_id': false,
        'employments.position_id': false,
        'employments.hire_date': false,
        phone: false,
    },
    toolbarActions: <EmployeeImportAction />,
};

export default createEntityCrudPage(config);
