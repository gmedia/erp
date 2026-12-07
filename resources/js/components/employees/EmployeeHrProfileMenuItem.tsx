'use client';

import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type Employee } from '@/types/employee';
import { useEmployeeHrProfileDrawer } from './EmployeeHrProfileContext';

/**
 * Item menu aksi baris "Profil HR". Izin mengikuti middleware backend
 * (`permission-any:employee,hr_payroll`): tanpa salah satunya item tidak tampil.
 */
export function EmployeeHrProfileMenuItem({
    employee,
}: Readonly<{ employee: Employee }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { open } = useEmployeeHrProfileDrawer();

    if (!can('employee') && !can('hr_payroll')) {
        return null;
    }

    return (
        <DropdownMenuItem onClick={() => open(employee)}>
            {t('page.employees.hr_profile.menu')}
        </DropdownMenuItem>
    );
}
