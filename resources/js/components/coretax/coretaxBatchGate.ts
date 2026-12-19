import {
    type CoretaxExportBatch,
    type CoretaxExportTemplate,
} from '@/types/tax';

export interface CoretaxBatchGate {
    /** Mode produksi dikunci dan dipaksa Simulasi: templat belum dipilih, nonaktif, atau belum U6. */
    forceSimulation: boolean;
    /** Peringatan U6 ditampilkan saat templat sudah dipilih tetapi nonaktif atau belum U6. */
    requiresU6Warning: boolean;
}

/**
 * Gerbang produksi U6 murni (tanpa React) agar mudah diuji. Fail-closed: tanpa templat terpilih,
 * templat nonaktif, atau templat tanpa persetujuan U6, mode produksi tidak tersedia.
 */
export function evaluateCoretaxBatchGate(
    template:
        | Pick<CoretaxExportTemplate, 'is_active' | 'is_u6_approved'>
        | null
        | undefined,
): CoretaxBatchGate {
    if (!template) {
        return { forceSimulation: true, requiresU6Warning: false };
    }

    const blocked = !template.is_active || !template.is_u6_approved;

    return { forceSimulation: blocked, requiresU6Warning: blocked };
}

/**
 * Tombol unduh hanya aktif bila batch selesai dan berkasnya ada. Batch produksi juga wajib
 * membawa bukti persetujuan U6 (consultant_signoff_ref) agar tidak ada berkas tanpa jejak.
 */
export function canDownloadCoretaxBatch(batch: {
    status: string;
    has_file: boolean;
    is_simulation: boolean;
    consultant_signoff_ref: string | null;
}): boolean {
    if (batch.status !== 'completed' || !batch.has_file) {
        return false;
    }

    if (!batch.is_simulation && !batch.consultant_signoff_ref) {
        return false;
    }

    return true;
}

/**
 * Validasi skema XSD hanya untuk batch XML yang artefaknya sudah dapat diunduh
 * (selesai, berkas ada, dan memenuhi gerbang U6 untuk produksi).
 */
export function canValidateCoretaxBatch(batch: CoretaxExportBatch): boolean {
    return canDownloadCoretaxBatch(batch) && batch.export_type.endsWith('_xml');
}
