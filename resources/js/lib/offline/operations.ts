/**
 * Deskriptor operasi offline-first untuk stocktake, goods receipt (T5C2-PR2, #1369), dan
 * kunjungan Field Sales (T5C2-PR2b, #1381).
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
 * - Field Sales Visit: check-in (POST koleksi), check-out/catatan (PATCH dokumen), dan lampiran
 *   foto (POST .../photos dengan `upload_id` dari chunk upload ber-purpose
 *   `field_sales_visit_photo`) bisa diantrekan. Semua mutasi idempoten lewat header
 *   `Idempotency-Key`; foto hanya diantrekan sebagai mutasi final berbasis `upload_id`, bukan
 *   berkas multipart. Batalkan kunjungan tetap online-only (di luar cakupan PR ini).
 */

export type OfflineOperationKey =
    | 'stocktake.saveCounts'
    | 'stocktake.saveDraft'
    | 'stocktake.submit'
    | 'goodsReceipt.saveDraft'
    | 'goodsReceipt.post'
    | 'fieldSales.checkIn'
    | 'fieldSales.checkOut'
    | 'fieldSales.updateNotes'
    | 'fieldSales.attachPhoto';

export type OfflineOperationStatus =
    | 'pending'
    | 'syncing'
    | 'synced'
    | 'conflict'
    | 'failed';

export interface OfflineOperationDescriptor {
    key: OfflineOperationKey;
    /** Metode HTTP yang dipakai untuk antrean dan jalur online. */
    method: 'POST' | 'PUT' | 'PATCH';
    /** Path relatif terhadap id dokumen; ditentukan oleh `buildOperationUrl`. */
    pathKind: 'items' | 'document' | 'collection' | 'photos';
    /** Boleh diantrekan saat offline. `false` = hanya online, UI harus memblokir saat offline. */
    offline: boolean;
    /** Operasi dengan `orderGroup` sama diurutkan (enqueue order). */
    orderGroup: 'stocktake' | 'goodsReceipt' | 'fieldSales';
    /** Alasan singkat untuk UI/handoff bila operasi online-only. */
    reasonIfOnlineOnly?: string;
}

type OperationGroup = OfflineOperationDescriptor['orderGroup'];

type OperationSpec = readonly [
    key: OfflineOperationKey,
    method: OfflineOperationDescriptor['method'],
    pathKind: OfflineOperationDescriptor['pathKind'],
    reasonIfOnlineOnly?: string,
];

interface OperationGroupSpec {
    orderGroup: OperationGroup;
    operations: readonly OperationSpec[];
}

/** Spesifikasi ringkas per operasi; `reasonIfOnlineOnly` terisi berarti operasi online-only. */
const OPERATION_GROUPS: readonly OperationGroupSpec[] = [
    {
        orderGroup: 'stocktake',
        operations: [
            ['stocktake.saveCounts', 'POST', 'items'],
            ['stocktake.saveDraft', 'PUT', 'document'],
            ['stocktake.submit', 'PUT', 'document'],
        ],
    },
    {
        orderGroup: 'goodsReceipt',
        operations: [
            ['goodsReceipt.saveDraft', 'PUT', 'document'],
            [
                'goodsReceipt.post',
                'PUT',
                'document',
                'Posting membuat stok, jurnal, dan qty PO; harus divalidasi terhadap server secara langsung.',
            ],
        ],
    },
    {
        orderGroup: 'fieldSales',
        operations: [
            ['fieldSales.checkIn', 'POST', 'collection'],
            ['fieldSales.checkOut', 'PATCH', 'document'],
            ['fieldSales.updateNotes', 'PATCH', 'document'],
            ['fieldSales.attachPhoto', 'POST', 'photos'],
        ],
    },
];

function defineOperation(
    key: OfflineOperationKey,
    method: OfflineOperationDescriptor['method'],
    pathKind: OfflineOperationDescriptor['pathKind'],
    orderGroup: OperationGroup,
    reasonIfOnlineOnly?: string,
): OfflineOperationDescriptor {
    if (reasonIfOnlineOnly === undefined) {
        return { key, method, pathKind, offline: true, orderGroup };
    }

    return {
        key,
        method,
        pathKind,
        offline: false,
        orderGroup,
        reasonIfOnlineOnly,
    };
}

function buildOfflineOperations(): Readonly<
    Record<OfflineOperationKey, OfflineOperationDescriptor>
> {
    const entries: [OfflineOperationKey, OfflineOperationDescriptor][] = [];

    for (const { orderGroup, operations } of OPERATION_GROUPS) {
        for (const [key, method, pathKind, reason] of operations) {
            entries.push([
                key,
                defineOperation(key, method, pathKind, orderGroup, reason),
            ]);
        }
    }

    return Object.fromEntries(entries) as Readonly<
        Record<OfflineOperationKey, OfflineOperationDescriptor>
    >;
}

export const OFFLINE_OPERATIONS = buildOfflineOperations();

const RESOURCE_PATH: Record<OfflineOperationDescriptor['orderGroup'], string> =
    {
        stocktake: '/api/inventory-stocktakes',
        goodsReceipt: '/api/goods-receipts',
        fieldSales: '/api/field-sales/visits',
    };

/**
 * Bangun URL operasi. Identifier publik yang dipakai: `id` numerik untuk jalur API stocktake/GR
 * (route ini masih berbasis id; ULID belum diterapkan pada modul ini), dan `ulid` untuk Field
 * Sales Visit (`fieldSales.checkIn` adalah koleksi sehingga tidak memerlukan id dokumen).
 */
export function buildOperationUrl(
    key: OfflineOperationKey,
    documentId?: number | string | null,
): string {
    const descriptor = OFFLINE_OPERATIONS[key];
    const basePath = RESOURCE_PATH[descriptor.orderGroup];

    if (descriptor.pathKind === 'collection') {
        return basePath;
    }

    if (documentId === null || documentId === undefined || documentId === '') {
        throw new Error('offline_operation_document_required');
    }

    const base = `${basePath}/${documentId}`;

    if (descriptor.pathKind === 'items') {
        return `${base}/items`;
    }

    if (descriptor.pathKind === 'photos') {
        return `${base}/photos`;
    }

    return base;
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

/** Purpose chunk upload foto kunjungan Field Sales (lihat `config/uploads.php`). */
export const FIELD_SALES_VISIT_PHOTO_PURPOSE = 'field_sales_visit_photo';

export interface FieldSalesCheckInInput {
    customer_id?: number | null;
    crm_lead_id?: number | null;
    purpose?: string | null;
    notes?: string | null;
    check_in_lat: number;
    check_in_lng: number;
    check_in_accuracy_m?: number | null;
    consent_given: boolean;
}

/**
 * Bentuk payload check-in yang stabil untuk antrean/online. Rujukan pelanggan/prospek hanya
 * dikirim bila terisi; field opsional lain dipertahankan apa adanya agar hash idempotensi klien
 * dan replay konsisten.
 */
export function buildFieldSalesCheckInPayload(
    input: FieldSalesCheckInInput,
): FieldSalesCheckInInput {
    const payload: FieldSalesCheckInInput = {
        check_in_lat: input.check_in_lat,
        check_in_lng: input.check_in_lng,
        consent_given: input.consent_given,
    };

    if (input.customer_id !== undefined && input.customer_id !== null) {
        payload.customer_id = input.customer_id;
    }
    if (input.crm_lead_id !== undefined && input.crm_lead_id !== null) {
        payload.crm_lead_id = input.crm_lead_id;
    }
    if (input.purpose !== undefined) {
        payload.purpose = input.purpose;
    }
    if (input.notes !== undefined) {
        payload.notes = input.notes;
    }
    if (
        input.check_in_accuracy_m !== undefined &&
        input.check_in_accuracy_m !== null
    ) {
        payload.check_in_accuracy_m = input.check_in_accuracy_m;
    }

    return payload;
}

export interface FieldSalesCheckOutInput {
    status?: 'completed';
    check_out_lat: number;
    check_out_lng: number;
    notes?: string | null;
}

export function buildFieldSalesCheckOutPayload(
    input: FieldSalesCheckOutInput,
): Required<
    Pick<FieldSalesCheckOutInput, 'status' | 'check_out_lat' | 'check_out_lng'>
> &
    Pick<FieldSalesCheckOutInput, 'notes'> {
    return {
        status: 'completed',
        check_out_lat: input.check_out_lat,
        check_out_lng: input.check_out_lng,
        ...(input.notes !== undefined ? { notes: input.notes } : {}),
    };
}

export function buildFieldSalesNotesPayload(notes: string | null): {
    notes: string | null;
} {
    return { notes };
}

export interface FieldSalesPhotoAttachInput {
    upload_id: string;
    taken_at?: string | null;
    lat?: number | string | null;
    lng?: number | string | null;
}

/**
 * Mutasi final lampiran foto memakai token chunk upload (`upload_id`) ber-purpose
 * `field_sales_visit_photo`, bukan berkas multipart. `upload_id` wajib terisi.
 */
export function buildFieldSalesPhotoAttachPayload(
    input: FieldSalesPhotoAttachInput,
): FieldSalesPhotoAttachInput {
    const uploadId = input.upload_id.trim();

    if (uploadId === '') {
        throw new Error('field_sales_photo_upload_id_required');
    }

    const payload: FieldSalesPhotoAttachInput = { upload_id: uploadId };

    if (input.taken_at !== undefined && input.taken_at !== null) {
        payload.taken_at = input.taken_at;
    }
    if (input.lat !== undefined && input.lat !== null) {
        payload.lat = input.lat;
    }
    if (input.lng !== undefined && input.lng !== null) {
        payload.lng = input.lng;
    }

    return payload;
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
        'fieldSales.checkIn': 0,
        'fieldSales.updateNotes': 1,
        'fieldSales.attachPhoto': 2,
        'fieldSales.checkOut': 3,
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
