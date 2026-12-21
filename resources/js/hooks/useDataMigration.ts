'use client';

import {
    isFinancialEntity,
    isPreCommitStatus,
} from '@/components/data-migration/data-migration-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    CutoverCommitResult,
    CutoverDryRunReport,
    CutoverRollbackResult,
    MigrationBatch,
    MigrationEntityType,
    MigrationPresetCatalog,
    MigrationReferencesResponse,
    MigrationRowStatus,
    MigrationSourceSystem,
    MigrationStagingRow,
    PaginatedResponse,
} from '@/types/data-migration';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

/**
 * Hook data Guided Cutover & Migration Wizard (T7A-PR5, #1606).
 * Semua URL batch memakai `ulid`; berkas hanya lewat token chunk upload.
 */

const API = '/api/data-migration';

export const MIGRATION_PRESETS_KEY = 'data-migration-presets';
export const MIGRATION_REFERENCES_KEY = 'data-migration-references';
export const MIGRATION_BATCHES_KEY = 'data-migration-batches';
export const MIGRATION_BATCH_KEY = 'data-migration-batch';
export const MIGRATION_ROWS_KEY = 'data-migration-rows';

/** Selang polling saat commit antrean masih berjalan. */
export const COMMIT_POLL_MS = 2000;

export type MigrationBatchListParams = {
    page: number;
    per_page: number;
    status?: string;
    entity_type?: string;
    q?: string;
};

export type MigrationRowListParams = {
    page: number;
    per_page: number;
    status?: MigrationRowStatus;
};

export function useMigrationPresets() {
    return useQuery<MigrationPresetCatalog>({
        queryKey: [MIGRATION_PRESETS_KEY],
        staleTime: 5 * 60_000,
        queryFn: async () => {
            const { data } = await axios.get(`${API}/presets`);

            return (data as { data: MigrationPresetCatalog }).data;
        },
    });
}

export function useMigrationReferences(
    enabled: boolean,
    companyScopeKey?: string | number | null,
) {
    return useQuery<MigrationReferencesResponse>({
        queryKey: [MIGRATION_REFERENCES_KEY, companyScopeKey ?? 'active'],
        enabled,
        staleTime: 5 * 60_000,
        queryFn: async () => {
            const { data } = await axios.get(`${API}/references`);

            return (data as { data: MigrationReferencesResponse }).data;
        },
    });
}

export type MigrationTemplateFormat = 'csv' | 'xlsx';

const TEMPLATE_FILENAME_PATTERN = /filename="([^"]+)"/i;

function templateFilename(header: unknown, fallbackFilename: string): string {
    let value = '';

    if (Array.isArray(header)) {
        value = typeof header[0] === 'string' ? header[0] : '';
    } else if (typeof header === 'string') {
        value = header;
    }

    const match = TEMPLATE_FILENAME_PATTERN.exec(value);

    return match?.[1] || fallbackFilename;
}

function triggerBlobDownload(blob: Blob, filename: string): void {
    const url = window.URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.URL.revokeObjectURL(url);
}

/**
 * Mengunduh template cutover CSV/XLSX lewat request terautentikasi lalu memicu unduhan browser.
 */
export async function downloadMigrationTemplate(
    sourceSystem: MigrationSourceSystem,
    entityType: MigrationEntityType,
    format: MigrationTemplateFormat,
    includeSample = false,
): Promise<string> {
    const response = await axios.get<Blob>(
        `${API}/templates/${sourceSystem}/${entityType}`,
        {
            params: { format, sample: includeSample ? 1 : 0 },
            responseType: 'blob',
        },
    );
    const filename = templateFilename(
        response.headers['content-disposition'],
        `cutover-${sourceSystem}-${entityType}.${format}`,
    );
    triggerBlobDownload(response.data, filename);

    return filename;
}

/**
 * Mengunduh paket ZIP seluruh template cutover untuk sistem sumber terpilih.
 */
export async function downloadMigrationTemplateBundle(
    sourceSystem: MigrationSourceSystem,
    format: MigrationTemplateFormat,
    includeSample = false,
): Promise<string> {
    const response = await axios.get<Blob>(
        `${API}/templates/${sourceSystem}/bundle`,
        {
            params: { format, sample: includeSample ? 1 : 0 },
            responseType: 'blob',
        },
    );
    const filename = templateFilename(
        response.headers['content-disposition'],
        `cutover-${sourceSystem}-bundle-${format}.zip`,
    );
    triggerBlobDownload(response.data, filename);

    return filename;
}

export function useMigrationBatches(params: MigrationBatchListParams) {
    return useQuery<PaginatedResponse<MigrationBatch>>({
        queryKey: [MIGRATION_BATCHES_KEY, params],
        queryFn: async () => {
            const { data } = await axios.get(`${API}/batches`, { params });

            return data as PaginatedResponse<MigrationBatch>;
        },
    });
}

/**
 * Batch finansial pra-commit yang sudah di-stage: calon anggota satu set dry-run/commit
 * (gerbang 39900 menilai seluruh set sekaligus).
 */
export function useCutoverCandidateBatches(enabled: boolean) {
    return useQuery<MigrationBatch[]>({
        queryKey: [MIGRATION_BATCHES_KEY, 'candidates'],
        enabled,
        queryFn: async () => {
            const { data } = await axios.get(`${API}/batches`, {
                params: { per_page: 100 },
            });

            return (data as PaginatedResponse<MigrationBatch>).data.filter(
                (batch) =>
                    isFinancialEntity(batch.entity_type) &&
                    isPreCommitStatus(batch.status) &&
                    batch.total_rows > 0,
            );
        },
    });
}

export function useMigrationBatch(ulid: string | null) {
    return useQuery<MigrationBatch>({
        queryKey: [MIGRATION_BATCH_KEY, ulid],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const { data } = await axios.get(`${API}/batches/${ulid}`);

            return (data as { data: MigrationBatch }).data;
        },
        refetchInterval: (query) =>
            query.state.data?.status === 'committing' ? COMMIT_POLL_MS : false,
    });
}

export function useMigrationRows(
    ulid: string | null,
    params: MigrationRowListParams,
    options: { refetchInterval?: number | false } = {},
) {
    return useQuery<PaginatedResponse<MigrationStagingRow>>({
        queryKey: [MIGRATION_ROWS_KEY, ulid, params],
        enabled: Boolean(ulid),
        refetchInterval: options.refetchInterval ?? false,
        queryFn: async () => {
            const { data } = await axios.get(`${API}/batches/${ulid}/rows`, {
                params,
            });

            return data as PaginatedResponse<MigrationStagingRow>;
        },
    });
}

/**
 * Menyegarkan seluruh cache migrasi. Batch yang sudah dikembalikan server langsung ditulis ke
 * cache detail agar wizard tidak sempat kembali ke langkah lama sebelum refetch selesai.
 */
function useInvalidateMigration() {
    const queryClient = useQueryClient();

    return (updated: MigrationBatch[] = []) => {
        for (const batch of updated) {
            queryClient.setQueryData([MIGRATION_BATCH_KEY, batch.ulid], batch);
        }

        void queryClient.invalidateQueries({
            queryKey: [MIGRATION_BATCHES_KEY],
        });
        void queryClient.invalidateQueries({ queryKey: [MIGRATION_BATCH_KEY] });
        void queryClient.invalidateQueries({ queryKey: [MIGRATION_ROWS_KEY] });
    };
}

export type CreateMigrationBatchPayload = {
    name?: string;
    source_system: MigrationSourceSystem;
    entity_type: MigrationEntityType;
    upload_id: string;
};

export function useCreateMigrationBatch() {
    const { t } = useTranslation();
    const invalidate = useInvalidateMigration();

    return useMutation({
        mutationFn: async (payload: CreateMigrationBatchPayload) => {
            const { data } = await axios.post(`${API}/batches`, payload);

            return (data as { data: MigrationBatch }).data;
        },
        onSuccess: (batch) => {
            toast.success(t('data_migration.ui.toast.batch_created'));
            invalidate([batch]);
        },
        onError: (error) => {
            handleApiError(error, t('data_migration.ui.toast.batch_failed'));
        },
    });
}

export type StageMigrationBatchPayload = {
    ulid: string;
    column_mapping?: Record<string, string>;
};

export function useStageMigrationBatch() {
    const { t } = useTranslation();
    const invalidate = useInvalidateMigration();

    return useMutation({
        mutationFn: async ({
            ulid,
            ...payload
        }: StageMigrationBatchPayload) => {
            const { data } = await axios.post(
                `${API}/batches/${ulid}/stage`,
                payload,
            );

            return (data as { data: MigrationBatch }).data;
        },
        onSuccess: (batch) => {
            toast.success(t('data_migration.ui.toast.staged'));
            invalidate([batch]);
        },
        onError: (error) => {
            handleApiError(error, t('data_migration.ui.toast.stage_failed'));
        },
    });
}

export type DryRunPayload = {
    /** Set batch finansial yang direkonsiliasi bersama; kosong = hanya `ulid`. */
    batch_ulids?: string[];
    cutover_date?: string;
};

/** Dry-run satu batch (`POST batches/{ulid}/dry-run`) atau set batch (`POST reconcile-dry-run`). */
export function useDryRun() {
    const { t } = useTranslation();
    const invalidate = useInvalidateMigration();

    return useMutation({
        mutationFn: async ({
            ulid,
            ...payload
        }: DryRunPayload & { ulid?: string }) => {
            const { data } = ulid
                ? await axios.post(`${API}/batches/${ulid}/dry-run`, {
                      cutover_date: payload.cutover_date,
                  })
                : await axios.post(`${API}/reconcile-dry-run`, payload);

            return (data as { data: CutoverDryRunReport }).data;
        },
        onSuccess: (report) => {
            toast[report.commit_ready ? 'success' : 'warning'](
                t(
                    report.commit_ready
                        ? 'data_migration.ui.toast.dry_run_ready'
                        : 'data_migration.ui.toast.dry_run_blocked',
                ),
            );
            invalidate();
        },
        onError: (error) => {
            handleApiError(error, t('data_migration.ui.toast.dry_run_failed'));
        },
    });
}

export type CommitPayload = {
    batch_ulids?: string[];
    cutover_date?: string;
    /** Batch master (customers/suppliers/products) di-commit per batch. */
    master_ulid?: string;
};

export function useCommitCutover() {
    const { t } = useTranslation();
    const invalidate = useInvalidateMigration();

    return useMutation({
        mutationFn: async ({ master_ulid, ...payload }: CommitPayload) => {
            const { data } = master_ulid
                ? await axios.post(`${API}/batches/${master_ulid}/commit`)
                : await axios.post(`${API}/commit`, payload);

            return (data as { data: CutoverCommitResult }).data;
        },
        onSuccess: (result) => {
            toast.success(
                t(
                    result.completed
                        ? 'data_migration.ui.toast.committed'
                        : 'data_migration.ui.toast.commit_started',
                ),
            );
            invalidate(result.batches);
        },
        onError: (error) => {
            handleApiError(error, t('data_migration.ui.toast.commit_failed'));
        },
    });
}

export type RollbackPayload = {
    batch_ulids: string[];
};

export function useRollbackCutover() {
    const { t } = useTranslation();
    const invalidate = useInvalidateMigration();

    return useMutation({
        mutationFn: async ({ batch_ulids }: RollbackPayload) => {
            const [single] = batch_ulids;
            const { data } =
                batch_ulids.length === 1
                    ? await axios.post(`${API}/batches/${single}/rollback`)
                    : await axios.post(`${API}/rollback`, { batch_ulids });

            return (data as { data: CutoverRollbackResult }).data;
        },
        onSuccess: (result) => {
            toast.success(t('data_migration.ui.toast.rolled_back'));
            invalidate(result.batches);
        },
        onError: (error) => {
            handleApiError(error, t('data_migration.ui.toast.rollback_failed'));
        },
    });
}
