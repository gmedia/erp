'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    MAINTENANCE_SCHEDULES_ENDPOINT,
    MAINTENANCE_SCHEDULES_QUERY_KEY,
    type AssetMaintenanceSchedule,
} from './types';

export function useAssetMaintenanceScheduleMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: MAINTENANCE_SCHEDULES_QUERY_KEY,
        });

    const create = useMutation({
        mutationFn: (payload: Record<string, unknown>) =>
            axios.post<{ data: AssetMaintenanceSchedule }>(
                MAINTENANCE_SCHEDULES_ENDPOINT,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('asset_maintenance_schedule.toast.created'));
            await refresh();
        },
    });

    const update = useMutation({
        mutationFn: ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Record<string, unknown>;
        }) =>
            axios.put<{ data: AssetMaintenanceSchedule }>(
                `${MAINTENANCE_SCHEDULES_ENDPOINT}/${ulid}`,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('asset_maintenance_schedule.toast.updated'));
            await refresh();
        },
    });

    const remove = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${MAINTENANCE_SCHEDULES_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('asset_maintenance_schedule.toast.deleted'));
            await refresh();
        },
        onError: (error) =>
            handleApiError(error, t('asset_maintenance_schedule.toast.failed')),
    });

    const generate = useMutation({
        mutationFn: (ulid: string) =>
            axios.post(`${MAINTENANCE_SCHEDULES_ENDPOINT}/${ulid}/generate`),
        onSuccess: async () => {
            toast.success(t('asset_maintenance_schedule.toast.generated'));
            await Promise.all([
                refresh(),
                queryClient.invalidateQueries({
                    queryKey: ['asset-maintenances'],
                }),
            ]);
        },
        onError: (error) =>
            handleApiError(error, t('asset_maintenance_schedule.toast.failed')),
    });

    return { create, update, remove, generate };
}
