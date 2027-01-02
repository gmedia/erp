'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleBlobApiError } from '@/utils/blobError';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    PERSONAL_DATA_INCIDENTS_ENDPOINT,
    PERSONAL_DATA_INCIDENTS_QUERY_KEY,
    type IncidentStepAction,
    type PersonalDataIncident,
} from './types';

export function usePersonalDataIncidentMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: PERSONAL_DATA_INCIDENTS_QUERY_KEY,
        });

    const refreshDetail = async (
        ulid: string,
        updated: PersonalDataIncident,
    ) => {
        queryClient.setQueryData(
            [...PERSONAL_DATA_INCIDENTS_QUERY_KEY, 'detail', ulid],
            updated,
        );
        await refresh();
    };

    const create = useMutation({
        mutationFn: (payload: Record<string, unknown>) =>
            axios.post<{ data: PersonalDataIncident }>(
                PERSONAL_DATA_INCIDENTS_ENDPOINT,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('personal_data_incident.toast.created'));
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
            axios.put<{ data: PersonalDataIncident }>(
                `${PERSONAL_DATA_INCIDENTS_ENDPOINT}/${ulid}`,
                payload,
            ),
        onSuccess: async (response, { ulid }) => {
            toast.success(t('personal_data_incident.toast.updated'));
            await refreshDetail(ulid, response.data.data);
        },
    });

    const remove = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${PERSONAL_DATA_INCIDENTS_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('personal_data_incident.toast.deleted'));
            await queryClient.invalidateQueries({
                queryKey: [...PERSONAL_DATA_INCIDENTS_QUERY_KEY, 'list'],
            });
        },
        onError: (error) =>
            handleApiError(error, t('personal_data_incident.toast.failed')),
    });

    const step = useMutation({
        mutationFn: ({
            ulid,
            action,
            payload,
        }: {
            ulid: string;
            action: IncidentStepAction;
            payload: Record<string, unknown>;
        }) =>
            axios.post<{ data: PersonalDataIncident }>(
                `${PERSONAL_DATA_INCIDENTS_ENDPOINT}/${ulid}/${action}`,
                payload,
            ),
        onSuccess: async (response, { ulid }) => {
            toast.success(t('personal_data_incident.toast.updated'));
            await refreshDetail(ulid, response.data.data);
        },
    });

    const approveClose = useMutation({
        mutationFn: (ulid: string) =>
            axios.post<{ data: PersonalDataIncident }>(
                `${PERSONAL_DATA_INCIDENTS_ENDPOINT}/${ulid}/approve-close`,
            ),
        onSuccess: async (response, ulid) => {
            toast.success(t('personal_data_incident.toast.closed'));
            await refreshDetail(ulid, response.data.data);
        },
        onError: (error) =>
            handleApiError(error, t('personal_data_incident.toast.failed')),
    });

    const downloadPdf = useMutation({
        mutationFn: async (incident: PersonalDataIncident) => {
            const response = await axios.get<Blob>(
                `${PERSONAL_DATA_INCIDENTS_ENDPOINT}/${incident.ulid}/report-pdf`,
                { responseType: 'blob' },
            );
            downloadBlob(response.data, `${incident.incident_number}.pdf`);
        },
        onError: (error) =>
            handleBlobApiError(error, t('personal_data_incident.toast.failed')),
    });

    return { create, update, remove, step, approveClose, downloadPdf };
}
