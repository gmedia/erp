import { type CoretaxExportTemplate } from '@/types/tax';

export interface CoretaxBatchGate {
    /** Templat belum disetujui U6: mode produksi dikunci dan dipaksa Simulasi. */
    forceSimulation: boolean;
    /** Templat terpilih belum disetujui U6 (untuk peringatan). */
    requiresU6Warning: boolean;
}

/**
 * Gerbang produksi U6 murni (tanpa React) agar mudah diuji. Templat `null` (belum dipilih)
 * tidak memaksa apa pun; submit tetap ditolak backend bila data tidak lengkap.
 */
export function evaluateCoretaxBatchGate(
    template: Pick<CoretaxExportTemplate, 'is_u6_approved'> | null | undefined,
): CoretaxBatchGate {
    if (!template) {
        return { forceSimulation: false, requiresU6Warning: false };
    }

    const blocked = !template.is_u6_approved;

    return { forceSimulation: blocked, requiresU6Warning: blocked };
}

/**
 * Tombol unduh hanya aktif bila batch selesai dan berkasnya ada. Batch produksi juga wajib
 * membawa bukti persetujuan U6 (consultant_signoff_ref) agar tidak ada berkas tanpa jejak.
 */
export function canDownloadCoretaxBatch(batch: {
    status: string;
    storage_path: string | null;
    is_simulation: boolean;
    consultant_signoff_ref: string | null;
}): boolean {
    if (batch.status !== 'completed' || !batch.storage_path) {
        return false;
    }

    if (!batch.is_simulation && !batch.consultant_signoff_ref) {
        return false;
    }

    return true;
}
