/**
 * Deskriptor operasi offline-first untuk stocktake dan goods receipt (T5C2-PR2, #1369).
 *
 * Modul ini murni (tanpa React/IndexedDB) agar aturan keputusan bisa diuji di Node. Setiap
 * operasi menyatakan:
 * - apakah boleh diantrekan saat offline (`offline`), dan
 * - kelompok ordering (`orderGroup`): operasi dalam kelompok yang sama dikirim berurutan sesuai
 *   urutan enqueue (antrean replay serial), sehingga "simpan hitungan" selalu terkirim sebelum
 *   "submit" untuk stocktake yang sama.
 *
 * Ringkasan keputusan:
 * - Stocktake: simpan hitungan baris (POST .../items) dan simpan draft (PUT) bisa diantrekan.
 *   Submit (PUT status=completed) juga bisa diantrekan dan diurutkan setelah hitungan induknya.
 * - Goods receipt: simpan draft (POST/PUT draft) bisa diantrekan. POSTING (PUT status=confirmed)
 *   TIDAK diantrekan: posting membuat movement stok, jurnal, dan qty PO diterima, serta bergantung
 *   pada keadaan PO/COA/periode yang harus divalidasi terhadap server saat itu juga. Antrean bisa
 *   memposting terhadap data yang sudah basi. Posting dilakukan online saja.
 */

export type OfflineOperationKey =
    | 'stocktake.saveCounts'
    | 'stocktake.saveDraft'
    | 'stocktake.submit'
    | 'goodsReceipt.saveDraft'
    | 'goodsReceipt.post';

export type OfflineOperationStatus =
    | 'pending'
    | 'syncing'
    | 'synced'
    | 'conflict'
    | 'failed';

export interface OfflineOperationDescriptor {
    key: OfflineOperationKey;
    /** Metode HTTP yang dipakai untuk antrean dan jalur online. */
    method: 'POST' | 'PUT';
    /** Path relatif terhadap id dokumen; ditentukan oleh `buildOperationUrl`. */
    pathKind: 'items' | 'document';
    /** Boleh diantrekan saat offline. `false` = hanya online, UI harus memblokir saat offline. */
    offline: boolean;
    /** Operasi dengan `orderGroup` sama diurutkan (enqueue order). */
    orderGroup: 'stocktake' | 'goodsReceipt';
    /** Alasan singkat untuk UI/handoff bila operasi online-only. */
    reasonIfOnlineOnly?: string;
}

export const OFFLINE_OPERATIONS: Readonly<
    Record<OfflineOperationKey, OfflineOperationDescriptor>
> = {
    'stocktake.saveCounts': {
        key: 'stocktake.saveCounts',
        method: 'POST',
        pathKind: 'items',
        offline: true,
        orderGroup: 'stocktake',
    },
    'stocktake.saveDraft': {
        key: 'stocktake.saveDraft',
        method: 'PUT',
        pathKind: 'document',
        offline: true,
        orderGroup: 'stocktake',
    },
    'stocktake.submit': {
        key: 'stocktake.submit',
        method: 'PUT',
        pathKind: 'document',
        offline: true,
        orderGroup: 'stocktake',
    },
    'goodsReceipt.saveDraft': {
        key: 'goodsReceipt.saveDraft',
        method: 'PUT',
        pathKind: 'document',
        offline: true,
        orderGroup: 'goodsReceipt',
    },
    'goodsReceipt.post': {
        key: 'goodsReceipt.post',
        method: 'PUT',
        pathKind: 'document',
        offline: false,
        orderGroup: 'goodsReceipt',
        reasonIfOnlineOnly:
            'Posting membuat stok, jurnal, dan qty PO; harus divalidasi terhadap server secara langsung.',
    },
};

const RESOURCE_PATH: Record<OfflineOperationDescriptor['orderGroup'], string> =
    {
        stocktake: '/api/inventory-stocktakes',
        goodsReceipt: '/api/goods-receipts',
    };

/**
 * Bangun URL operasi. Identifier publik yang dipakai: `id` numerik untuk jalur API stocktake/GR
 * (route ini masih berbasis id; ULID belum diterapkan pada modul ini).
 */
export function buildOperationUrl(
    key: OfflineOperationKey,
    documentId: number | string,
): string {
    const descriptor = OFFLINE_OPERATIONS[key];
    const base = `${RESOURCE_PATH[descriptor.orderGroup]}/${documentId}`;

    return descriptor.pathKind === 'items' ? `${base}/items` : base;
}

/** Apakah operasi boleh diantrekan dalam kondisi offline. */
export function canQueueOffline(key: OfflineOperationKey): boolean {
    return OFFLINE_OPERATIONS[key].offline;
}

/**
 * Dari status offline + jenis operasi, tentukan apakah aksi harus diantrekan atau dijalankan
 * langsung. Operasi online-only saat offline menghasilkan `blocked` agar UI memberi tahu pengguna.
 */
export function resolveOperationRoute(
    key: OfflineOperationKey,
    isOnline: boolean,
): 'direct' | 'queue' | 'blocked' {
    if (isOnline) {
        return 'direct';
    }

    return canQueueOffline(key) ? 'queue' : 'blocked';
}

export interface StocktakeCountLine {
    product_id: number;
    unit_id: number;
    system_quantity: number | string;
    counted_quantity: number | string | null;
    notes?: string | null;
}

// Replace semantics: the backend deletes any line missing from `items`, so always send the full list.
export function buildSaveCountsBody(
    currentItems: readonly StocktakeCountLine[],
    edited: StocktakeCountLine,
    expectedUpdatedAt: string | null,
): {
    items: StocktakeCountLine[];
    expected_updated_at: string | null;
} {
    const hasLine = currentItems.some(
        (line) => line.product_id === edited.product_id,
    );
    const merged = hasLine
        ? currentItems.map((line) =>
              line.product_id === edited.product_id ? edited : line,
          )
        : [...currentItems, edited];

    return { items: merged, expected_updated_at: expectedUpdatedAt };
}

/**
 * Baris form stocktake: id berupa string dari select async, sehingga harus dinormalkan ke
 * numerik sebelum dikirim.
 */
export interface StocktakeFormLine {
    product_id: string | number;
    unit_id: string | number;
    system_quantity: number | string;
    counted_quantity: number | string | null | undefined;
    notes?: string | null;
}

/**
 * Ubah baris form menjadi bentuk kawat backend. Mengembalikan `null` bila id belum valid
 * (baris belum lengkap sehingga tidak boleh dikirim).
 */
export function toStocktakeCountLine(
    line: StocktakeFormLine,
): StocktakeCountLine | null {
    const productId = Number(line.product_id);
    const unitId = Number(line.unit_id);

    if (!Number.isInteger(productId) || productId <= 0) {
        return null;
    }
    if (!Number.isInteger(unitId) || unitId <= 0) {
        return null;
    }

    return {
        product_id: productId,
        unit_id: unitId,
        system_quantity: line.system_quantity,
        counted_quantity: line.counted_quantity ?? null,
        notes: line.notes ?? null,
    };
}

export function buildStocktakeSaveCountsPayload(
    currentItems: readonly StocktakeFormLine[],
    edited: StocktakeFormLine,
    expectedUpdatedAt: string | null,
): ReturnType<typeof buildSaveCountsBody> | null {
    const editedLine = toStocktakeCountLine(edited);
    if (!editedLine) {
        return null;
    }

    const current = currentItems
        .map((line) => toStocktakeCountLine(line))
        .filter((line): line is StocktakeCountLine => line !== null);

    return buildSaveCountsBody(current, editedLine, expectedUpdatedAt);
}

export type OfflineSyncState = 'none' | 'pending' | 'conflict' | 'failed';

export interface SyncRecordLike {
    url: string;
    status: OfflineOperationStatus;
}

export function summarizeSyncState(
    records: readonly SyncRecordLike[],
    url: string,
): OfflineSyncState {
    const mine = records.filter((record) => record.url === url);

    if (mine.some((record) => record.status === 'conflict')) {
        return 'conflict';
    }
    if (mine.some((record) => record.status === 'failed')) {
        return 'failed';
    }
    if (
        mine.some(
            (record) =>
                record.status === 'pending' || record.status === 'syncing',
        )
    ) {
        return 'pending';
    }

    return 'none';
}

/**
 * Urutan pengiriman antar operasi dalam satu kelompok: operasi yang lebih awal di `ordered`
 * (mis. simpan hitungan sebelum submit) harus lolos dahulu. Mengembalikan indeks prioritas.
 */
export const OPERATION_PRIORITY: Readonly<Record<OfflineOperationKey, number>> =
    {
        'stocktake.saveCounts': 0,
        'stocktake.saveDraft': 1,
        'stocktake.submit': 2,
        'goodsReceipt.saveDraft': 0,
        'goodsReceipt.post': 1,
    };

export interface DocumentOperationInput {
    entity: 'stocktake' | 'goodsReceipt';
    status: string | null | undefined;
    documentId: number | string | null;
}

export function resolveDocumentOperation(
    input: DocumentOperationInput,
): OfflineOperationKey | null {
    if (input.documentId === null || input.documentId === undefined) {
        return null;
    }

    if (input.entity === 'stocktake') {
        return input.status === 'completed'
            ? 'stocktake.submit'
            : 'stocktake.saveDraft';
    }

    return input.status === 'confirmed'
        ? 'goodsReceipt.post'
        : 'goodsReceipt.saveDraft';
}

/**
 * Susun ulang daftar operasi tertunda agar hitungan/draft selalu sebelum submit/posting untuk
 * kelompok yang sama. Urutan enqueue (stabil) dipertahankan di dalam prioritas yang sama.
 */
export function orderOperations<T extends { key: OfflineOperationKey }>(
    items: readonly T[],
): T[] {
    // Sort per orderGroup lalu tulis ke slot asal: antar-kelompok tetap urutan enqueue.
    const slots = items.map((item, index) => ({ item, index }));
    const result: T[] = [...items];

    for (const group of new Set(
        items.map((item) => OFFLINE_OPERATIONS[item.key].orderGroup),
    )) {
        const members = slots.filter(
            ({ item }) => OFFLINE_OPERATIONS[item.key].orderGroup === group,
        );
        const sorted = [...members].sort(
            (a, b) =>
                OPERATION_PRIORITY[a.item.key] - OPERATION_PRIORITY[b.item.key],
        );

        members.forEach((member, n) => {
            const next = sorted[n];
            if (next) {
                result[member.index] = next.item;
            }
        });
    }

    return result;
}
