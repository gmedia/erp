import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

import type { PaginatedResponse } from '@/components/wms/wms-types';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';

import type {
    ApplicantStage,
    ConvertApplicantResponse,
    JobApplicant,
    JobVacancy,
    VacancyStatus,
} from './types';

export const RECRUITMENT_QUERY_ROOT = 'hr-recruitment';

export const RECRUITMENT_ENDPOINTS = {
    vacancies: '/api/job-vacancies',
    applicants: '/api/job-applicants',
    offers: '/api/job-offers',
} as const;

export interface RecruitmentListParams {
    page: number;
    perPage: number;
    search?: string;
    status?: string;
    stage?: string;
    jobVacancyId?: string;
}

export function useRecruitmentList<T>(
    endpoint: string,
    scope: string,
    params: RecruitmentListParams,
) {
    return useQuery({
        queryKey: [
            RECRUITMENT_QUERY_ROOT,
            scope,
            params.page,
            params.perPage,
            params.search ?? '',
            params.status ?? '',
            params.stage ?? '',
            params.jobVacancyId ?? '',
        ],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<T>>(endpoint, {
                params: {
                    page: params.page,
                    per_page: params.perPage,
                    search: params.search || undefined,
                    status: params.status || undefined,
                    stage: params.stage || undefined,
                    job_vacancy_id: params.jobVacancyId || undefined,
                },
            });

            return data;
        },
    });
}

export function useInvalidateRecruitment() {
    const queryClient = useQueryClient();

    return () =>
        queryClient.invalidateQueries({ queryKey: [RECRUITMENT_QUERY_ROOT] });
}

export function useRecruitmentSaveMutation(
    endpoint: string,
    editing: { ulid: string } | null,
    onSaved: () => void,
) {
    const invalidate = useInvalidateRecruitment();

    return useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(endpoint, payload);
            } else {
                await axios.put(`${endpoint}/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            onSaved();
            void invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });
}

export function useVacancyStatusMutation() {
    const invalidate = useInvalidateRecruitment();

    return useMutation({
        mutationFn: async ({
            ulid,
            status,
        }: {
            ulid: string;
            status: VacancyStatus;
        }) => {
            const { data } = await axios.post<{ data: JobVacancy }>(
                `${RECRUITMENT_ENDPOINTS.vacancies}/${ulid}/transition`,
                { status },
            );

            return data.data;
        },
        onSuccess: () => {
            void invalidate();
        },
    });
}

export function useApplicantStageMutation() {
    const invalidate = useInvalidateRecruitment();

    return useMutation({
        mutationFn: async ({
            ulid,
            stage,
        }: {
            ulid: string;
            stage: ApplicantStage;
        }) => {
            const { data } = await axios.post<{ data: JobApplicant }>(
                `${RECRUITMENT_ENDPOINTS.applicants}/${ulid}/transition`,
                { stage },
            );

            return data.data;
        },
        onSuccess: () => {
            void invalidate();
        },
    });
}

export function useConvertApplicantMutation() {
    const invalidate = useInvalidateRecruitment();

    return useMutation({
        mutationFn: async (ulid: string) => {
            const { data } = await axios.post<ConvertApplicantResponse>(
                `${RECRUITMENT_ENDPOINTS.applicants}/${ulid}/convert`,
            );

            return data;
        },
        onSuccess: () => {
            void invalidate();
        },
    });
}
