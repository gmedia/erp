import axios from '@/lib/axios';
import { useHookToast } from '@/utils/i18nFallback';
import { isAxiosError } from 'axios';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';

export const useEmployeePermissions = () => {
    const [loading, setLoading] = useState(false);
    const [selectedPermissions, setSelectedPermissions] = useState<number[]>(
        [],
    );
    // Last state known to the server, tagged with its owner so it is never read for another employee.
    const [savedPermissions, setSavedPermissions] = useState<{
        employeeId: string;
        ids: number[];
    } | null>(null);
    const tToast = useHookToast();

    const fetchPermissions = useCallback(
        async (employeeId: string) => {
            if (!employeeId) {
                setSelectedPermissions([]);
                return;
            }

            setLoading(true);
            try {
                const response = await axios.get(
                    `/api/employees/${employeeId}/permissions`,
                );
                const ids: number[] = response.data.map(Number);
                setSelectedPermissions(ids);
                setSavedPermissions({ employeeId, ids });
            } catch (error) {
                console.error('Failed to fetch permissions', error);
                toast.error(
                    tToast(
                        'employee_permissions_fetch_failed',
                        'Failed to fetch employee permissions.',
                    ),
                );
            } finally {
                setLoading(false);
            }
        },
        [tToast],
    );

    const updatePermissions = useCallback(
        async (employeeId: string, permissions: number[]) => {
            if (!employeeId) return;

            setLoading(true);
            try {
                await axios.post(`/api/employees/${employeeId}/permissions`, {
                    permissions: permissions,
                });
                setSavedPermissions({ employeeId, ids: permissions });
                toast.success(
                    tToast(
                        'employee_permissions_updated',
                        'Permissions updated successfully.',
                    ),
                );
            } catch (error) {
                console.error('Failed to update permissions', error);
                // The server says which permissions the user may not grant.
                const message = isAxiosError<{ message?: string }>(error)
                    ? error.response?.data?.message
                    : undefined;
                toast.error(
                    message ||
                        tToast(
                            'employee_permissions_update_failed',
                            'Failed to update permissions.',
                        ),
                );
            } finally {
                setLoading(false);
            }
        },
        [tToast],
    );

    return {
        loading,
        selectedPermissions,
        setSelectedPermissions,
        savedPermissions,
        fetchPermissions,
        updatePermissions,
    };
};
