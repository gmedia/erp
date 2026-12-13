'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { EmployeeHrProfileProvider } from '@/components/employees/EmployeeHrProfileContext';
import { EmployeeHrProfileMenuItem } from '@/components/employees/EmployeeHrProfileMenuItem';
import { useTranslation } from '@/contexts/i18n-context';
import { type Employee } from '@/types/employee';
import { employeeConfig } from '@/utils/entity-configs/employee';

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

/** Aksi baris "Profil HR"; izinnya diperiksa di dalam item menu. */
function hrProfileActionItems(employee: Employee) {
    return [<EmployeeHrProfileMenuItem key="hr-profile" employee={employee} />];
}

const config = {
    ...employeeConfig,
    getExtraActionItems: hrProfileActionItems,
    defaultColumnVisibility: {
        'employments.branch_id': false,
        'employments.position_id': false,
        'employments.hire_date': false,
        phone: false,
    },
    toolbarActions: <EmployeeImportAction />,
};

const EmployeesCrudPage = createEntityCrudPage(config);

export default function EmployeesPage() {
    return (
        <EmployeeHrProfileProvider>
            <EmployeesCrudPage />
        </EmployeeHrProfileProvider>
    );
}
