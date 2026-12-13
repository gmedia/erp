/**
 * Pembungkus IndexedDB tipis untuk antrean offline (T5C2-PR1, #1368). Tanpa dependensi baru.
 *
 * Store:
 * - `queue` : satu record per mutasi tertunda (payload sudah terenkripsi, lihat crypto.ts).
 * - `meta`  : pasangan key/value kecil (mis. penanda versi skema).
 *
 * Semua operasi memakai IDBDatabase langsung; error dilempar apa adanya agar pemanggil bisa
 * memutuskan retry. Modul ini tidak menyimpan state global selain koneksi yang di-cache.
 */

export const OFFLINE_DB_NAME = 'erp-offline';
export const OFFLINE_DB_VERSION = 1;
export const QUEUE_STORE = 'queue';
export const META_STORE = 'meta';

let dbPromise: Promise<IDBDatabase> | null = null;

export function openOfflineDb(
    name: string = OFFLINE_DB_NAME,
): Promise<IDBDatabase> {
    if (dbPromise && name === OFFLINE_DB_NAME) {
        return dbPromise;
    }

    const promise = new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(name, OFFLINE_DB_VERSION);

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
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () =>
            reject(new Error('Offline database upgrade is blocked'));
    });

    if (name === OFFLINE_DB_NAME) {
        dbPromise = promise;
        // Kegagalan membuka DB tidak di-cache; panggilan berikutnya mencoba lagi.
        promise.catch(() => {
            dbPromise = null;
        });
    }

    return promise;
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
}
