/**
 * Pembungkus IndexedDB tipis untuk antrean offline (T5C2-PR1, #1368). Tanpa dependensi baru.
 *
 * Store:
 * - `queue`      : satu record per mutasi tertunda (payload sudah terenkripsi, lihat crypto.ts).
 * - `meta`       : pasangan key/value kecil (mis. kunci web non-extractable).
 * - `quarantine` : record yang gagal verifikasi checksum/struktur. Dipindah ke sini (tidak
 *                  dihapus) agar bisa diperiksa. Lihat integrity.ts.
 *
 * Versi 2 hanya menambah store `quarantine` (T5C2-PR3, #1370); upgrade dari v1 tidak mengubah
 * data yang sudah ada.
 *
 * Semua operasi memakai IDBDatabase langsung; error dilempar apa adanya agar pemanggil bisa
 * memutuskan retry. Modul ini tidak menyimpan state global selain koneksi yang di-cache.
 */

export const OFFLINE_DB_BASE_NAME = 'erp-offline';
export const OFFLINE_DB_VERSION = 2;
export const QUEUE_STORE = 'queue';
export const META_STORE = 'meta';
export const QUARANTINE_STORE = 'quarantine';

export interface OfflineNamespace {
    company: string;
    userId: number;
}

let activeNamespace: OfflineNamespace | null = null;
let dbPromise: Promise<IDBDatabase> | null = null;

export function namespaceDbName(namespace: OfflineNamespace): string {
    return `${OFFLINE_DB_BASE_NAME}:${encodeURIComponent(namespace.company)}:${namespace.userId}`;
}

// Switching namespace drops the cached connection so no write lands in the previous account's DB.
export function setOfflineNamespace(namespace: OfflineNamespace | null): void {
    if (
        activeNamespace?.company === namespace?.company &&
        activeNamespace?.userId === namespace?.userId
    ) {
        return;
    }

    activeNamespace = namespace;
    dbPromise = null;
}

export function getOfflineNamespace(): OfflineNamespace | null {
    return activeNamespace;
}

export function openOfflineDb(): Promise<IDBDatabase> {
    const namespace = activeNamespace;
    if (!namespace) {
        return Promise.reject(new Error('offline_namespace_missing'));
    }
    if (dbPromise) {
        return dbPromise;
    }

    const promise = new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(
            namespaceDbName(namespace),
            OFFLINE_DB_VERSION,
        );

        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains(QUEUE_STORE)) {
                db.createObjectStore(QUEUE_STORE, {
                    keyPath: 'clientMutationId',
                });
            }
            if (!db.objectStoreNames.contains(META_STORE)) {
                db.createObjectStore(META_STORE, { keyPath: 'key' });
            }
            if (!db.objectStoreNames.contains(QUARANTINE_STORE)) {
                db.createObjectStore(QUARANTINE_STORE, {
                    keyPath: 'clientMutationId',
                });
            }
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () =>
            reject(new Error('Offline database upgrade is blocked'));
    });

    dbPromise = promise;
    // Failed opens are not cached so the next call retries.
    promise.catch(() => {
        dbPromise = null;
    });

    return promise;
}

/**
 * Hapus seluruh antrean namespace `namespace` dari perangkat (dipanggil saat logout). Koneksi
 * di-cache ditutup dulu agar penghapusan tidak terblokir.
 */
export async function deleteOfflineNamespace(
    namespace: OfflineNamespace,
): Promise<void> {
    if (dbPromise) {
        const connection = await dbPromise.catch(() => null);
        connection?.close();
        dbPromise = null;
    }

    await new Promise<void>((resolve, reject) => {
        const request = indexedDB.deleteDatabase(namespaceDbName(namespace));
        request.onsuccess = () => resolve();
        request.onerror = () => reject(request.error);
        request.onblocked = () =>
            reject(new Error('Offline database delete is blocked'));
    });
}

function requestToPromise<T>(request: IDBRequest<T>): Promise<T> {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

export async function getRecord<T>(
    store: string,
    key: IDBValidKey,
    db?: IDBDatabase,
): Promise<T | undefined> {
    const connection = db ?? (await openOfflineDb());
    const tx = connection.transaction(store, 'readonly');

    return requestToPromise(tx.objectStore(store).get(key)) as Promise<
        T | undefined
    >;
}

export async function putRecord<T>(
    store: string,
    value: T,
    db?: IDBDatabase,
): Promise<void> {
    const connection = db ?? (await openOfflineDb());
    const tx = connection.transaction(store, 'readwrite');
    tx.objectStore(store).put(value);

    await transactionDone(tx);
}

export async function deleteRecord(
    store: string,
    key: IDBValidKey,
    db?: IDBDatabase,
): Promise<void> {
    const connection = db ?? (await openOfflineDb());
    const tx = connection.transaction(store, 'readwrite');
    tx.objectStore(store).delete(key);

    await transactionDone(tx);
}

export async function getAllRecords<T>(
    store: string,
    db?: IDBDatabase,
): Promise<T[]> {
    const connection = db ?? (await openOfflineDb());
    const tx = connection.transaction(store, 'readonly');

    return (await requestToPromise(tx.objectStore(store).getAll())) as T[];
}

function transactionDone(tx: IDBTransaction): Promise<void> {
    return new Promise((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error ?? new Error('Transaction aborted'));
    });
}

/** Hanya untuk test: tutup dan lepas cache koneksi. */
export function resetOfflineDbCacheForTests(): void {
    dbPromise = null;
    activeNamespace = null;
}
