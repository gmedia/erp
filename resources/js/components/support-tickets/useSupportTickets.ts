'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    SUPPORT_TICKETS_ENDPOINT,
    SUPPORT_TICKETS_QUERY_KEY,
    type SupportTicket,
    type SupportTicketComment,
    type TicketStatus,
} from './types';

export function useSupportTicketDetail(ulid: string | undefined) {
    return useQuery<SupportTicket>({
        queryKey: [...SUPPORT_TICKETS_QUERY_KEY, 'detail', ulid],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const response = await axios.get<{ data: SupportTicket }>(
                `${SUPPORT_TICKETS_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });
}

export function useSupportTicketMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidateAll = () =>
        queryClient.invalidateQueries({ queryKey: SUPPORT_TICKETS_QUERY_KEY });

    const setDetail = (ticket: SupportTicket) => {
        queryClient.setQueryData(
            [...SUPPORT_TICKETS_QUERY_KEY, 'detail', ticket.ulid],
            ticket,
        );
    };

    const create = useMutation({
        mutationFn: (payload: Record<string, unknown>) =>
            axios.post<{ data: SupportTicket }>(
                SUPPORT_TICKETS_ENDPOINT,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('support_tickets.toast.created'));
            await invalidateAll();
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
            axios.put<{ data: SupportTicket }>(
                `${SUPPORT_TICKETS_ENDPOINT}/${ulid}`,
                payload,
            ),
        onSuccess: async (response) => {
            toast.success(t('support_tickets.toast.updated'));
            setDetail(response.data.data);
            await invalidateAll();
        },
    });

    const remove = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${SUPPORT_TICKETS_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('support_tickets.toast.deleted'));
            await queryClient.invalidateQueries({
                queryKey: [...SUPPORT_TICKETS_QUERY_KEY, 'list'],
            });
        },
        onError: (error) =>
            handleApiError(error, t('support_tickets.toast.failed')),
    });

    const transition = useMutation({
        mutationFn: ({
            ulid,
            status,
        }: {
            ulid: string;
            status: TicketStatus;
        }) =>
            axios.post<{ data: SupportTicket }>(
                `${SUPPORT_TICKETS_ENDPOINT}/${ulid}/transition`,
                { status },
            ),
        onSuccess: async (response) => {
            toast.success(t('support_tickets.toast.transitioned'));
            setDetail(response.data.data);
            await invalidateAll();
        },
        onError: (error) =>
            handleApiError(error, t('support_tickets.toast.failed')),
    });

    const addComment = useMutation({
        mutationFn: ({
            ulid,
            body,
            is_internal,
        }: {
            ulid: string;
            body: string;
            is_internal: boolean;
        }) =>
            axios.post<{ data: SupportTicketComment }>(
                `${SUPPORT_TICKETS_ENDPOINT}/${ulid}/comments`,
                { body, is_internal },
            ),
        onSuccess: async (_response, { ulid }) => {
            toast.success(t('support_tickets.toast.comment_added'));
            await Promise.all([
                invalidateAll(),
                queryClient.invalidateQueries({
                    queryKey: [...SUPPORT_TICKETS_QUERY_KEY, 'detail', ulid],
                }),
            ]);
        },
        onError: (error) =>
            handleApiError(error, t('support_tickets.toast.failed')),
    });

    return { create, update, remove, transition, addComment };
}
