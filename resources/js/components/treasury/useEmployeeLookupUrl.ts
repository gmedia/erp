import { useAuth } from '@/contexts/auth-context';
import { usePermissions } from '@/hooks/usePermissions';

/**
 * URL pemilih karyawan untuk formulir Treasury: user tanpa `view_all_branches`
 * hanya melihat karyawan di cabangnya sendiri.
 */
export function useEmployeeLookupUrl(): string {
    const { can } = usePermissions();
    const { employee } = useAuth();
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;

    return !can('view_all_branches') && ownBranchId !== null
        ? `/api/employees?branch_id=${ownBranchId}`
        : '/api/employees';
}
