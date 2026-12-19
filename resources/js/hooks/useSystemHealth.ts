import axios from '@/lib/axios';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

export type SystemHealthStatus =
    'ok' | 'warning' | 'failed' | 'crashed' | 'skipped' | 'unknown';

export interface SystemHealthComponent {
    name: string;
    label: string;
    status: SystemHealthStatus;
    summary: string | null;
    summary_code: string | null;
    message: string | null;
    message_code: string | null;
    message_params: Record<string, string>;
    meta: Record<string, unknown>;
}

export interface SystemHealthHistoryItem {
    check: string;
    status: SystemHealthStatus;
    message: string | null;
    message_code: string | null;
    message_params: Record<string, string>;
    checked_at: string;
}

export interface SystemHealthData {
    checked_at: string | null;
    overall: 'ok' | 'warning' | 'failed' | 'unknown';
    components: SystemHealthComponent[];
    history: SystemHealthHistoryItem[];
    thresholds: Record<string, number>;
    version: {
        app: string;
        php: string;
        laravel: string;
    };
}

const QUERY_KEY = ['system-health'];

export function useSystemHealth() {
    return useQuery<SystemHealthData>({
        queryKey: QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get('/api/system-health');
            return response.data;
        },
        staleTime: 30_000,
    });
}

export function useRunSystemHealthCheck() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async () => {
            const response = await axios.post('/api/system-health/run');
            return response.data as SystemHealthData & { message: string };
        },
        onSuccess: (data) => {
            queryClient.setQueryData<SystemHealthData>(QUERY_KEY, data);
        },
    });
}

export interface BackupArchive {
    id: string;
    created_at: string;
    size_bytes: number;
}

export interface BackupArchiveSummary {
    count: number;
    total_size_bytes: number;
    newest_at: string | null;
}

export interface BackupArchiveList {
    archives: BackupArchive[];
    summary: BackupArchiveSummary;
}

const BACKUPS_QUERY_KEY = ['system-health', 'backups'];

export interface TelemetryStatusData {
    enabled: boolean;
    service_name: string;
    exporter_protocol: string;
    endpoint_configured: boolean;
    endpoint_host: string | null;
    allow_private_network: boolean;
    sample_rate: number;
    max_spans_per_batch: number;
    connect_timeout_seconds: number;
    timeout_seconds: number;
    configured_header_names: string[];
    octane_safe: boolean;
    redaction_rules: string[];
}

const TELEMETRY_STATUS_QUERY_KEY = ['telemetry-status'];

export function useTelemetryStatus() {
    return useQuery<TelemetryStatusData>({
        queryKey: TELEMETRY_STATUS_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get('/api/telemetry-status');
            return response.data;
        },
        staleTime: 30_000,
        retry: false,
    });
}

export function useBackupArchives(enabled = true) {
    return useQuery<BackupArchiveList>({
        queryKey: BACKUPS_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get('/api/system-health/backups');
            return response.data;
        },
        staleTime: 30_000,
        enabled,
    });
}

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

export async function downloadBackupArchive(
    id: string,
    filename: string,
): Promise<void> {
    const response = await axios.get(
        `/api/system-health/backups/${encodeURIComponent(id)}/download`,
        { responseType: 'blob' },
    );

    const url = window.URL.createObjectURL(response.data as Blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.URL.revokeObjectURL(url);
}
