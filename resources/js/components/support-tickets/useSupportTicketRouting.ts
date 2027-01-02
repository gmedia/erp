'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT,
    SUPPORT_TICKET_ASSIGNMENT_RULES_QUERY_KEY,
    type SupportTicketAssignmentRule,
} from './types';

export function useSupportTicketAssignmentRules() {
    return useQuery<SupportTicketAssignmentRule[]>({
        queryKey: [...SUPPORT_TICKET_ASSIGNMENT_RULES_QUERY_KEY, 'list'],
        queryFn: async () => {
            const response = await axios.get<{
                data: SupportTicketAssignmentRule[];
            }>(SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT, {
                params: { per_page: 100 },
            });

            return response.data.data ?? [];
        },
    });
}

export function useSupportTicketRoutingMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidateRuleList = () =>
        queryClient.invalidateQueries({
            queryKey: [...SUPPORT_TICKET_ASSIGNMENT_RULES_QUERY_KEY, 'list'],
        });

    const create = useMutation({
        mutationFn: (payload: Record<string, unknown>) =>
            axios.post<{ data: SupportTicketAssignmentRule }>(
                SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('support_tickets.routing.toast.created'));
            await invalidateRuleList();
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
            axios.put<{ data: SupportTicketAssignmentRule }>(
                `${SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT}/${ulid}`,
                payload,
            ),
        onSuccess: async () => {
            toast.success(t('support_tickets.routing.toast.updated'));
            await invalidateRuleList();
        },
    });

    const toggleActive = useMutation({
        mutationFn: ({
            ulid,
            is_active,
        }: {
            ulid: string;
            is_active: boolean;
        }) =>
            axios.put<{ data: SupportTicketAssignmentRule }>(
                `${SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT}/${ulid}`,
                { is_active },
            ),
        onSuccess: async () => {
            toast.success(t('support_tickets.routing.toast.toggled'));
            await invalidateRuleList();
        },
        onError: (error) =>
            handleApiError(error, t('support_tickets.routing.toast.failed')),
    });

    const remove = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('support_tickets.routing.toast.deleted'));
            await invalidateRuleList();
        },
        onError: (error) =>
            handleApiError(error, t('support_tickets.routing.toast.failed')),
    });

    return { create, update, toggleActive, remove };
}
