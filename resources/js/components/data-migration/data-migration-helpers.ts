import type { BadgeVariant } from '@/components/ui/badge';
import type {
    CutoverBlockingReason,
    CutoverRejection,
    MigrationBatch,
    MigrationBatchStatus,
    MigrationEntityType,
    MigrationRowStatus,
    MigrationStagingRow,
} from '@/types/data-migration';
import { isAxiosError } from 'axios';

export const WIZARD_STEPS = [
    'upload',
    'mapping',
    'staging',
    'dry_run',
    'commit',
] as const;

export type WizardStep = (typeof WIZARD_STEPS)[number];

/** Entity finansial wajib dry-run dan commit sebagai satu set (gerbang 39900). */
export const FINANCIAL_ENTITY_TYPES: readonly MigrationEntityType[] = [
    'gl_opening_balances',
    'open_ar_invoices',
    'open_ap_bills',
    'opening_inventory',
    'fixed_assets',
];

export const MASTER_ENTITY_TYPES: readonly MigrationEntityType[] = [
    'customers',
    'suppliers',
    'products',
];

const PRE_COMMIT_STATUSES: readonly MigrationBatchStatus[] = [
    'draft',
    'uploaded',
    'staged',
    'validated',
    'dry_run_failed',
];

export function isFinancialEntity(
    entityType: string | null | undefined,
): boolean {
    return FINANCIAL_ENTITY_TYPES.includes(entityType as MigrationEntityType);
}

export function isPreCommitStatus(
    status: MigrationBatchStatus | null | undefined,
): boolean {
    return status != null && PRE_COMMIT_STATUSES.includes(status);
}

export function batchStatusVariant(
    status: MigrationBatchStatus | null | undefined,
): BadgeVariant {
    switch (status) {
        case 'validated':
        case 'committed':
            return 'success';
        case 'staged':
            return 'info';
        case 'committing':
            return 'warning';
        case 'dry_run_failed':
        case 'failed':
            return 'destructive-soft';
        case 'rolled_back':
            return 'neutral';
        default:
            return 'outline';
    }
}

export function rowStatusVariant(
    status: MigrationRowStatus | null | undefined,
): BadgeVariant {
    switch (status) {
        case 'valid':
        case 'committed':
            return 'success';
        case 'invalid':
            return 'destructive-soft';
        case 'rolled_back':
            return 'neutral';
        default:
            return 'outline';
    }
}

export function batchDisplayName(
    batch: Pick<MigrationBatch, 'name' | 'source_filename' | 'ulid'>,
): string {
    return batch.name || batch.source_filename || batch.ulid;
}

/**
 * Indeks langkah tertinggi yang boleh dibuka untuk status batch saat ini.
 * Tanpa batch hanya langkah unggah; langkah commit baru terbuka setelah dry-run lolos.
 */
export function unlockedStepIndex(batch: MigrationBatch | null): number {
    if (batch === null) {
        return 0;
    }

    switch (batch.status) {
        case 'draft':
        case 'uploaded':
            return 1;
        case 'staged':
        case 'dry_run_failed':
            return 3;
        default:
            return 4;
    }
}

export function stepFromParam(value: string | null): WizardStep | null {
    return WIZARD_STEPS.find((step) => step === value) ?? null;
}

/** Langkah awal yang masuk akal untuk batch yang baru dibuka. */
export function defaultStepForBatch(batch: MigrationBatch): WizardStep {
    switch (batch.status) {
        case 'draft':
        case 'uploaded':
            return 'mapping';
        case 'staged':
            return 'staging';
        case 'dry_run_failed':
            return 'dry_run';
        default:
            return 'commit';
    }
}

export function resolveStep(
    batch: MigrationBatch | null,
    requested: WizardStep | null,
): WizardStep {
    if (batch === null) {
        return 'upload';
    }

    const wanted = WIZARD_STEPS.indexOf(
        requested ?? defaultStepForBatch(batch),
    );

    return WIZARD_STEPS[Math.min(wanted, unlockedStepIndex(batch))] ?? 'upload';
}

export function normalizeRowErrors(
    errors: MigrationStagingRow['errors'] | null | undefined,
): Array<{ field: string; messages: string[] }> {
    if (!errors || Array.isArray(errors)) {
        return [];
    }

    return Object.entries(errors).map(([field, messages]) => ({
        field,
        messages: Array.isArray(messages)
            ? messages.map(String)
            : [String(messages)],
    }));
}

/** Nilai ringkas baris staging untuk kolom pratinjau (field pertama yang terisi). */
export function rowPreview(
    row: MigrationStagingRow,
    fields: string[],
    limit = 3,
): Array<{ field: string; value: string }> {
    const source =
        row.normalized_payload && !Array.isArray(row.normalized_payload)
            ? row.normalized_payload
            : row.payload;
    const preview: Array<{ field: string; value: string }> = [];

    for (const field of fields) {
        const value = source?.[field];

        if (value === null || value === undefined || value === '') {
            continue;
        }

        preview.push({ field, value: String(value) });

        if (preview.length >= limit) {
            break;
        }
    }

    return preview;
}

export function missingRequiredFields(
    mapping: Record<string, string>,
    requiredFields: string[],
): string[] {
    return requiredFields.filter((field) => !mapping[field]);
}

function isBlockingReason(value: unknown): value is CutoverBlockingReason {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof (value as { code?: unknown }).code === 'string' &&
        typeof (value as { message?: unknown }).message === 'string'
    );
}

/**
 * Rincian penolakan gerbang commit/rollback (`CutoverRejectedException`):
 * `{message, error_code, data: {blocking_reasons, non_zero_39900_branches}}`.
 */
export function extractCutoverRejection(
    error: unknown,
): CutoverRejection | null {
    if (!isAxiosError(error) || !error.response) {
        return null;
    }

    const body = error.response.data as
        { message?: unknown; error_code?: unknown; data?: unknown } | undefined;

    if (!body || typeof body.message !== 'string') {
        return null;
    }

    const data =
        body.data && typeof body.data === 'object'
            ? (body.data as Record<string, unknown>)
            : {};
    const nonZero = Array.isArray(data.non_zero_39900_branches)
        ? (data.non_zero_39900_branches as Array<Record<string, unknown>>).map(
              (branch) => ({
                  branch_name:
                      typeof branch.branch_name === 'string'
                          ? branch.branch_name
                          : null,
                  net_39900_balance:
                      typeof branch.net_39900_balance === 'string'
                          ? branch.net_39900_balance
                          : null,
              }),
          )
        : [];

    return {
        message: body.message,
        errorCode: typeof body.error_code === 'string' ? body.error_code : null,
        reasons: Array.isArray(data.blocking_reasons)
            ? data.blocking_reasons.filter(isBlockingReason)
            : [],
        nonZeroBranches: nonZero,
    };
}
