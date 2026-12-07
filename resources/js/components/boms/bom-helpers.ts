import type { BadgeVariant } from '@/components/ui/badge';
import type {
    BomItem,
    BomVersionItem,
    BomVersionStatus,
} from '@/types/manufacturing-bom';

export const BOM_API_ENDPOINT = '/api/boms';
export const BOM_QUERY_KEY = ['boms'];

/** Sama dengan aturan backend `SaveBomRequest` / `ExplodeBomRequest` (tanpa notasi ilmiah). */
export const QUANTITY_PATTERN = /^\d{1,11}(\.\d{1,4})?$/;
export const OVERHEAD_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;
export const WASTE_PATTERN = /^\d{1,3}(\.\d{1,2})?$/;
export const SEQUENCE_PATTERN = /^\d{1,5}$/;

export const BOM_VERSION_STATUSES: readonly BomVersionStatus[] = [
    'draft',
    'active',
    'archived',
];

export const BOM_VERSION_VARIANT: Record<BomVersionStatus, BadgeVariant> = {
    draft: 'warning',
    active: 'success',
    archived: 'neutral',
};

export type BomVersionAction = 'clone' | 'activate' | 'archive';

export function bomVersionPath(
    bom: Pick<BomItem, 'ulid'>,
    version: Pick<BomVersionItem, 'ulid'>,
    action: BomVersionAction,
): string {
    return `${BOM_API_ENDPOINT}/${bom.ulid}/versions/${version.ulid}/${action}`;
}

/** Versi diurutkan dari yang terbaru. */
export function sortedVersions(bom: BomItem | undefined): BomVersionItem[] {
    return [...(bom?.versions ?? [])].sort(
        (a, b) => b.version_number - a.version_number,
    );
}

export function findActiveVersion(bom: BomItem): BomVersionItem | null {
    return bom.versions.find((version) => version.status === 'active') ?? null;
}

export function findLatestDraft(bom: BomItem): BomVersionItem | null {
    return (
        sortedVersions(bom).find((version) => version.status === 'draft') ??
        null
    );
}

/** Versi yang ditampilkan di daftar: aktif, kalau tidak ada yang terbaru. */
export function findDisplayVersion(bom: BomItem): BomVersionItem | null {
    return findActiveVersion(bom) ?? sortedVersions(bom)[0] ?? null;
}

export function isDecimalWithin(
    value: string,
    pattern: RegExp,
    min: number,
    max: number,
): boolean {
    const parsed = Number(value);

    return pattern.test(value) && parsed >= min && parsed <= max;
}
