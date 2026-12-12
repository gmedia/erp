/**
 * Verifikasi pindai barcode untuk konfirmasi picking (T5C1-PR6, #1319).
 *
 * Picker memindai kode bin (barcode atau kode lokasi) lalu SKU/lot. Fungsi murni ini
 * membandingkan input dengan data tugas sebelum request `confirm-pick` dikirim,
 * sehingga kesalahan pindai tertangkap di perangkat tanpa round-trip.
 */

export type PickScanTask = {
    source_bin?: {
        code?: string | null;
        barcode?: string | null;
    } | null;
    product?: {
        code?: string | null;
    } | null;
    lot?: {
        lot_number?: string | null;
    } | null;
};

export type PickScanInput = {
    binCode: string;
    productCode: string;
    lotNumber: string;
};

export type PickScanError = 'bin' | 'product' | 'lot';

export type PickScanResult = { ok: true } | { ok: false; error: PickScanError };

function normalize(value: string | null | undefined): string {
    return (value ?? '').trim().toUpperCase();
}

/**
 * Aturan:
 * - Bin cocok bila sama dengan `source_bin.barcode` ATAU `source_bin.code`.
 * - Produk cocok bila sama dengan SKU (`product.code`).
 * - Lot wajib sama dengan `lot.lot_number` bila tugas memiliki lot; bila tugas tanpa lot,
 *   input lot harus kosong.
 */
export function verifyPickScan(
    task: PickScanTask,
    input: PickScanInput,
): PickScanResult {
    const bin = normalize(input.binCode);

    // Wajib dipindai: input kosong tidak boleh melewati verifikasi (bypass scanner).
    if (bin === '') {
        return { ok: false, error: 'bin' };
    }

    const binMatches = [task.source_bin?.barcode, task.source_bin?.code]
        .map(normalize)
        .filter((value) => value !== '')
        .includes(bin);

    if (!binMatches) {
        return { ok: false, error: 'bin' };
    }

    const product = normalize(input.productCode);

    if (product === '' || product !== normalize(task.product?.code)) {
        return { ok: false, error: 'product' };
    }

    const lot = normalize(input.lotNumber);
    const expectedLot = normalize(task.lot?.lot_number);

    if (expectedLot === '') {
        if (lot !== '') {
            return { ok: false, error: 'lot' };
        }

        return { ok: true };
    }

    if (lot === '' || lot !== expectedLot) {
        return { ok: false, error: 'lot' };
    }

    return { ok: true };
}
