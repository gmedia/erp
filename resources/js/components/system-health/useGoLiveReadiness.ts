import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';

export type GoLiveReadinessOverallStatus = 'ready' | 'attention' | 'blocked';

export type GoLiveReadinessCheckStatus = 'ok' | 'warning' | 'failed';

export type GoLiveReadinessScope = 'company' | 'installation';

export interface GoLiveReadinessCheck {
    code: string;
    scope: GoLiveReadinessScope;
    status: GoLiveReadinessCheckStatus;
    title_key: string;
    detail_key: string;
    detail_params: Record<string, string | number>;
    action_url: string;
}

export interface GoLiveReadinessData {
    overall_status: GoLiveReadinessOverallStatus;
    score: number;
    max_score: number;
    company_id: number;
    checks: GoLiveReadinessCheck[];
}

const READINESS_QUERY_KEY = ['system-health', 'readiness'];

export function useGoLiveReadiness(enabled = true) {
    return useQuery<GoLiveReadinessData>({
        queryKey: READINESS_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get('/api/system-health/readiness');
            return response.data;
        },
        staleTime: 30_000,
        enabled,
    });
}
