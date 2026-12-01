'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { employeeConfig } from '@/utils/entityConfigs';

const config = {
    ...employeeConfig,
    defaultColumnVisibility: {
        'employments.branch_id': false,
        'employments.position_id': false,
        'employments.hire_date': false,
        phone: false,
    },
    toolbarActions: (
        <ImportDialog
            permission="employee.create"
            title="Import Employees"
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
    ),
};

export default createEntityCrudPage(config);
