import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    ApplyPermissionPresetResponse,
    PermissionPreset,
    PermissionPresetPayload,
} from '@/types/permission-preset';
import { translateOr } from '@/utils/i18nFallback';
import { PresetApplicationMode } from '@/utils/permissionPresets';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { useCallback } from 'react';
import { toast } from 'sonner';

const PRESETS_URL = '/api/permission-presets';
const PRESETS_QUERY_KEY = ['permission-presets'];

export function usePermissionPresets({ enabled }: { enabled: boolean }) {
    return useQuery({
        queryKey: PRESETS_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get<{ data: PermissionPreset[] }>(
                PRESETS_URL,
            );

            return response.data.data;
        },
        enabled,
    });
}

/** Name and description to show: built-in presets are translated by their fixed code. */
export function usePresetText() {
    const { t } = useTranslation();

    return useCallback(
        (preset: PermissionPreset) => {
            const description = preset.description ?? '';

            if (!preset.is_system) {
                return { name: preset.name, description };
            }

            const prefix = `permission_presets.ui.system.${preset.code}`;

            return {
                name: translateOr(t, `${prefix}.name`, preset.name),
                description: translateOr(
                    t,
                    `${prefix}.description`,
                    description,
                ),
            };
        },
        [t],
    );
}

function useErrorToast() {
    const { t } = useTranslation();

    return useCallback(
        (error: unknown, key: string, fallback: string) => {
            const message = isAxiosError<{ message?: string }>(error)
                ? error.response?.data?.message
                : undefined;

            toast.error(message || translateOr(t, key, fallback));
        },
        [t],
    );
}

export function useSavePermissionPreset() {
    const queryClient = useQueryClient();
    const { t } = useTranslation();
    const toastError = useErrorToast();

    return useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid?: string;
            payload: PermissionPresetPayload;
        }) => {
            const response = ulid
                ? await axios.put<{ data: PermissionPreset }>(
                      `${PRESETS_URL}/${ulid}`,
                      payload,
                  )
                : await axios.post<{ data: PermissionPreset }>(
                      PRESETS_URL,
                      payload,
                  );

            return response.data.data;
        },
        onSuccess: async (_preset, { ulid }) => {
            toast.success(
                ulid
                    ? t('permission_presets.ui.toast.updated')
                    : t('permission_presets.ui.toast.created'),
            );
            await queryClient.invalidateQueries({
                queryKey: PRESETS_QUERY_KEY,
            });
        },
        onError: (error) => {
            toastError(
                error,
                'permission_presets.ui.toast.save_failed',
                'Failed to save the preset.',
            );
        },
    });
}

export function useDeletePermissionPreset() {
    const queryClient = useQueryClient();
    const { t } = useTranslation();
    const toastError = useErrorToast();

    return useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${PRESETS_URL}/${ulid}`);
        },
        onSuccess: async () => {
            toast.success(t('permission_presets.ui.toast.deleted'));
            await queryClient.invalidateQueries({
                queryKey: PRESETS_QUERY_KEY,
            });
        },
        onError: (error) => {
            toastError(
                error,
                'permission_presets.ui.toast.delete_failed',
                'Failed to delete the preset.',
            );
        },
    });
}

export function useApplyPermissionPreset() {
    const { t } = useTranslation();
    const toastError = useErrorToast();

    return useMutation({
        mutationFn: async ({
            employeeUlid,
            presetId,
            mode,
        }: {
            employeeUlid: string;
            presetId: number;
            mode: PresetApplicationMode;
        }) => {
            const response = await axios.post<ApplyPermissionPresetResponse>(
                `/api/employees/${employeeUlid}/apply-permission-preset`,
                { preset_id: presetId, mode },
            );

            return response.data;
        },
        onSuccess: (data) => {
            toast.success(
                data.message || t('permission_presets.ui.toast.applied'),
            );
        },
        onError: (error) => {
            toastError(
                error,
                'permission_presets.ui.toast.apply_failed',
                'Failed to apply the preset.',
            );
        },
    });
}
