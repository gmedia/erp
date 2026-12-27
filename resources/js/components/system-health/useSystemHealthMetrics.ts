import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';

export interface SystemHealthMetricsResponse {
    generated_at: string;
    cache_ttl_seconds: number;
    database: {
        driver: string;
        available: boolean;
        threads_connected: number | null;
        threads_running: number | null;
        max_connections: number | null;
        connection_usage_pct: number | null;
        buffer_pool_hit_ratio_pct: number | null;
        row_lock_waits: number | null;
        slow_queries: number | null;
        db_size_mb: number | null;
        top_tables: Array<{ name: string; size_mb: number }>;
    };
    queues: {
        connection: string;
        failed_jobs: number | null;
        queues: Array<{ name: string; pending: number | null }>;
    };
    cache: {
        driver: string;
        backend: string;
        used_memory_mb: number | null;
        maxmemory_mb: number | null;
        evicted_keys: number | null;
        hit_rate_pct: number | null;
    };
    php: {
        version: string;
        sapi: string;
        memory_limit_mb: number | null;
        memory_limit_raw: string;
        current_memory_mb: number;
        opcache_enabled: boolean;
    };
    storage: {
        disk_free_gb: number | null;
        disk_total_gb: number | null;
        disk_used_pct: number | null;
    };
    backups: {
        available: boolean;
        count: number | null;
        newest_at: string | null;
        age_hours: number | null;
    };
}

export function useSystemHealthMetrics() {
    return useQuery<SystemHealthMetricsResponse>({
        queryKey: ['system-health', 'metrics'],
        queryFn: async () => {
            const response = await axios.get<SystemHealthMetricsResponse>(
                '/api/system-health/metrics',
            );

            return response.data;
        },
        staleTime: 15_000,
        refetchInterval: 30_000,
    });
}
