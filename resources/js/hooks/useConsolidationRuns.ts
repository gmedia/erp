import axios from '@/lib/axios';
import type {
    ConsolidationRunDetail,
    ConsolidationRunSummary,
} from '@/types/consolidation';
import { useToastTranslator } from '@/utils/i18nFallback';
import {
    useMutation,
    useQuery,
    useQueryClient,
    type QueryClient,
} from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { toast } from 'sonner';

const RUNS_KEY = ['consolidation-runs'] as const;
const runKey = (ulid: string | null) => ['consolidation-run', ulid] as const;

export interface ConsolidationRunPayload {
    parent_company_id: number;
    fiscal_year_id: number;
    as_of_date: string;
    reporting_currency_id: number;
    notes?: string;
}

export interface ConsolidationEliminationPayload {
    elimination_type: string;
    debit_account_code: string;
    credit_account_code: string;
    amount: string;
    source_company_id?: number;
    target_company_id?: number;
    description?: string;
}

export interface MutationResult<T> {
    data?: T;
    errors?: Record<string, string[]>;
    message?: string;
}

async function runMutation<T>(
    action: () => Promise<T>,
    onError: (message: string) => void,
): Promise<MutationResult<T>> {
    try {
        return { data: await action() };
    } catch (error) {
        if (isAxiosError(error)) {
            const body = error.response?.data as
                | { message?: string; errors?: Record<string, string[]> }
                | undefined;

            if (body?.errors) {
                return { errors: body.errors, message: body.message };
            }

            onError(body?.message ?? error.message);

            return { message: body?.message ?? error.message };
        }

        onError(String(error));

        return { message: String(error) };
    }
}

function refreshRun(
    queryClient: QueryClient,
    ulid: string,
    detail: ConsolidationRunDetail,
) {
    queryClient.setQueryData(runKey(ulid), detail);
    void queryClient.invalidateQueries({ queryKey: RUNS_KEY });
}

export function useConsolidationRuns(enabled = true) {
    return useQuery<ConsolidationRunSummary[]>({
        queryKey: RUNS_KEY,
        enabled,
        queryFn: async () => {
            const response = await axios.get('/api/consolidation-runs', {
                params: { per_page: 15 },
            });

            return response.data.data;
        },
    });
}

export function useConsolidationRun(ulid: string | null, enabled = true) {
    return useQuery<ConsolidationRunDetail>({
        queryKey: runKey(ulid),
        enabled: enabled && ulid !== null,
        queryFn: async () => {
            const response = await axios.get(`/api/consolidation-runs/${ulid}`);

            return response.data.data;
        },
    });
}

export function useConsolidationActions(ulid: string | null) {
    const queryClient = useQueryClient();
    const tToast = useToastTranslator('consolidation_toast');

    const createRun = useMutation({
        mutationFn: (payload: ConsolidationRunPayload) =>
            runMutation(
                async () => {
                    const response = await axios.post(
                        '/api/consolidation-runs',
                        payload,
                    );

                    return response.data.data as ConsolidationRunDetail;
                },
                (message) => toast.error(message),
            ),
        onSuccess: (result) => {
            if (result.data) {
                refreshRun(queryClient, result.data.ulid, result.data);
                toast.success(
                    tToast('run_created', 'Consolidation run created.'),
                );
            }
        },
    });

    const addElimination = useMutation({
        mutationFn: (payload: ConsolidationEliminationPayload) =>
            runMutation(
                async () => {
                    if (!ulid) {
                        throw new Error('Missing consolidation run.');
                    }

                    const response = await axios.post(
                        `/api/consolidation-runs/${ulid}/eliminations`,
                        payload,
                    );

                    return response.data.data as ConsolidationRunDetail;
                },
                (message) => toast.error(message),
            ),
        onSuccess: (result) => {
            if (result.data) {
                refreshRun(queryClient, result.data.ulid, result.data);
                toast.success(
                    tToast('elimination_added', 'Manual elimination added.'),
                );
            }
        },
    });

    const removeElimination = useMutation({
        mutationFn: (eliminationUlid: string) =>
            runMutation(
                async () => {
                    if (!ulid) {
                        throw new Error('Missing consolidation run.');
                    }

                    const response = await axios.delete(
                        `/api/consolidation-runs/${ulid}/eliminations/${eliminationUlid}`,
                    );

                    return response.data.data as ConsolidationRunDetail;
                },
                (message) => toast.error(message),
            ),
        onSuccess: (result) => {
            if (result.data) {
                refreshRun(queryClient, result.data.ulid, result.data);
                toast.success(
                    tToast(
                        'elimination_removed',
                        'Manual elimination removed.',
                    ),
                );
            }
        },
    });

    const lockRun = useMutation({
        mutationFn: () =>
            runMutation(
                async () => {
                    if (!ulid) {
                        throw new Error('Missing consolidation run.');
                    }

                    const response = await axios.post(
                        `/api/consolidation-runs/${ulid}/lock`,
                    );

                    return response.data.data as ConsolidationRunDetail;
                },
                (message) => toast.error(message),
            ),
        onSuccess: (result) => {
            if (result.data) {
                refreshRun(queryClient, result.data.ulid, result.data);
                toast.success(
                    tToast('run_locked', 'Consolidation run locked.'),
                );
            }
        },
    });

    const recomputeRun = useMutation({
        mutationFn: () =>
            runMutation(
                async () => {
                    if (!ulid) {
                        throw new Error('Missing consolidation run.');
                    }

                    const response = await axios.post(
                        `/api/consolidation-runs/${ulid}/recompute`,
                    );

                    return response.data.data as ConsolidationRunDetail;
                },
                (message) => toast.error(message),
            ),
        onSuccess: (result) => {
            if (result.data) {
                refreshRun(queryClient, result.data.ulid, result.data);
                toast.success(
                    tToast('run_recomputed', 'Consolidation run recomputed.'),
                );
            }
        },
    });

    return {
        createRun,
        addElimination,
        removeElimination,
        lockRun,
        recomputeRun,
    };
}
